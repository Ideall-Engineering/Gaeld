# Feature Specification: Aufträge zuklappen und nach Zahlungsjahr filtern

**Feature Branch**: `feature/beleg-aufteilen`

**Created**: 2026-12-06

**Status**: Freigegeben 2026-12-06, umgesetzt

**Input**: In der Auftragsliste sollen sich Projekte zuklappen lassen (Vorgabe: aufgeklappt). Dazu ein Filter nach Jahr, um abzuschätzen, welche Zahlungen im nächsten Jahr kommen.

## Warum

- Die Liste ist lang. Wer nur ein Projekt ansehen will, scrollt an allen anderen vorbei.
- Das Jahr oben steuert nur die gebuchten Zahlen. Welche Aufträge ihr Geld erst im nächsten Jahr bringen, sieht man heute nicht.

## Ausgangslage

- `Projects/Index.vue` gruppiert die Aufträge nach Projekt. Filter (Status, Personen, Projekt, Sortierung) merkt sich der Browser im `localStorage`.
- Das Steering kennt schon, wann das Geld eines Auftrags erwartet wird: Zahlungsdatum (`payment_expected_on`), sonst Abrechnungsmonat (`billing_month`), sonst Zieltermin (`target_date`). Diese drei Felder liefert `ProjectQuery::tree` schon an die Seite.

## Ansätze

| Ansatz | Was er bedeutet | Entscheid |
|---|---|---|
| A. Eigene Spalte «Zahlung erwartet» mit Jahresfilter | Spalte mit dem Monat, im Spaltenkopf nach Jahr filterbar wie Status. Das Jahr oben bleibt für die gebuchten Zahlen. | **Gewählt** (2026-12-06). |
| B. Das Jahr oben filtert auch die Liste | Bei 2027 nur Aufträge, deren Geld 2027 kommt. | Verworfen: Ertrag und Ausgaben oben wären für ein kommendes Jahr fast leer, Aufträge mit Kosten im einen und Zahlung im anderen Jahr fielen aus einer der beiden Ansichten. |

## Verhalten

1. **Zuklappen**: Jedes Projekt hat links neben dem Namen einen Pfeil. Ein Klick klappt die Aufträge darunter zu oder auf, die Kopfzeile mit den Summen bleibt sichtbar. Vorgabe ist aufgeklappt. Der Browser merkt sich, welche Projekte zugeklappt sind (gleicher Speicher wie die Filter). Auch «Ohne Projekt» lässt sich zuklappen.
2. **Spalte «Zahlung erwartet»**: zeigt je Auftrag den Monat, in dem das Geld erwartet wird, nach derselben Regel wie das Steering (Zahlungsdatum, sonst Abrechnungsmonat, sonst Zieltermin). Ohne eines davon bleibt die Zelle leer.
3. **Filter im Spaltenkopf**: Auswahl der Jahre, die in der Liste vorkommen, plus «ohne Datum». Mehrfachauswahl wie bei Status. Der Filter wird gemerkt und von «Alles zurücksetzen» geleert, und er erscheint als Chip wie die anderen Filter.
4. **Summen**: Die Summe «erwartet» je Projekt rechnet wie heute, aber nur mit den Aufträgen, die der Filter zeigt.
5. **Sortieren**: Die Spalte lässt sich nach Datum sortieren, Aufträge ohne Datum stehen am Ende.

## Nicht Teil davon

- Keine Änderung am Server, an der Datenbank oder am Steering.
- Das Jahr oben und die Kennzahlen (Ertrag, Ausgaben, Netto, Marge) bleiben wie sie sind.
- Der Betrag «erwartet» wird nicht neu berechnet (zum Beispiel offene Rechnungsbeträge bei «Rechnung gesendet»). Das wäre ein eigener Schritt.

## Entscheide von Claude (zur Durchsicht)

- Der Monat wird als «03.2027» angezeigt, wie andere Monatsangaben in Gäld; ein volles Zahlungsdatum ebenfalls als Monat, damit die Spalte schmal bleibt.
- Aufträge ohne Datum stehen unter «ohne Datum» und nicht wie im Steering unter dem laufenden Jahr. So fällt auf, wo ein Datum fehlt.

## Nachtrag 2026-12-06: nur das Zahlungsdatum

Die Spalte «Zahlung erwartet» und ihr Jahresfilter lesen nur noch das Feld Zahlungsdatum (`payment_expected_on`), wie die Liste der offenen Aufträge im Steering (Spec 017). Zieltermin und Abrechnungsmonat zählen nicht mehr: der Zieltermin sagt, wann die Arbeit fertig sein soll, nicht wann bezahlt wird. Angezeigt wird das volle Datum. Ohne Zahlungsdatum bleibt die Zelle leer und der Auftrag fällt im Filter unter «ohne Datum».

## Nachtrag 2026-12-06: das Jahr oben filtert die Aufträge

Der Jahresfilter im Spaltenkopf «Zahlung erwartet» entfällt, die Spalte sortiert nur noch. Stattdessen filtert das Jahr oben auf der Seite auch die Aufträge: Ein Auftrag mit Zahlungsdatum erscheint nur im Jahr seines Zahlungsdatums, ausser er hat Buchungen im gewählten Jahr (sie zählen in Ertrag und Ausgaben oben). Aufträge ohne Zahlungsdatum erscheinen in jedem Jahr. Das Datum steht zweistellig, zum Beispiel 01.12.2027.


## Nachtrag 2026-12-06: Totalzeile

Unter den Projekten steht eine Zeile «Total» mit der Zahl der gezeigten Aufträge, Netto und «erwartet», summiert über die gezeigten Projekte. Sie folgt damit dem Jahr oben und allen Filtern. Bei nur einem Projekt entfällt sie.
