# Feature Specification: Steering, offene Aufträge mit Zahlungsdatum

**Feature Branch**: `feature/beleg-aufteilen`

**Created**: 2026-12-06

**Status**: Freigegeben 2026-12-06, umgesetzt

**Input**: Im Abschnitt «Was noch erwartet wird» die noch erwarteten Einnahmen aufteilen: sicher (die Arbeit hat begonnen) und Aufträge, die noch offen sind, aber schon ein Zahlungsdatum in diesem Jahr haben.

## Warum

- Heute zählen nur Aufträge in Arbeit, mit gesendeter Rechnung oder erledigt. Ein offener Auftrag, dessen Zahlung schon geplant ist, fehlt ganz, auch wenn er wahrscheinlich kommt.
- Ins Ergebnis gehört trotzdem nur, was zugesagt ist.

## Ansätze

| Ansatz | Was er bedeutet | Entscheid |
|---|---|---|
| A. Getrennt zeigen, nicht mitrechnen | Ergebnis und Bankstand rechnen nur mit dem Sicheren. Darunter die offenen Aufträge und eine Zeile «Ergebnis mit offenen Aufträgen». | **Gewählt** (2026-12-06). |
| B. Voll mitrechnen | Beide Zeilen zählen in Ergebnis, Bankstand und Monatsgrafik. | Verworfen: Das Steering würde mit Geld rechnen, das noch nicht zugesagt ist. |

## Verhalten

1. Die Zeile «Noch erwartete Einnahmen» heisst neu «Noch erwartete Einnahmen, sicher». Inhalt und Betrag bleiben gleich.
2. Unter «Ergebnis aus noch Erwartetem» folgen, sobald es solche Aufträge gibt, «Offene Aufträge mit Zahlungsdatum» und «Ergebnis mit offenen Aufträgen», je für dieses und das nächste Jahr.
3. Dazu zählt ein Auftrag mit Status «Offen», dessen Feld Zahlungsdatum im Jahr liegt, mit dem Rest seines erwarteten Betrags (wie das Steering ihn rechnet). Abrechnungsmonat oder Zieltermin allein genügen nicht. «Offerte gesendet» zählt nicht.
4. Ein Klick auf die Zeile öffnet die Liste dieser Aufträge unter den offenen Zahlungseingängen, im gewählten Jahr. Das Zahlungsdatum lässt sich dort direkt ändern.
5. Bankstand, Monatsgrafik, Jahresergebnis und Spielraum bleiben unverändert.

## Technisch

- `SteeringService::forYear` liefert zusätzlich `pending_payments` und `pending_payments_next_year`, gleich aufgebaut wie `open_payments` (mit Namen der Personen).
- Test: `SteeringTest::test_open_jobs_with_a_payment_date_are_listed_apart_and_not_counted`.

## Nachtrag 2026-12-06: Jahr sichtbar

Die Liste «Offene Aufträge mit Zahlungsdatum» folgt dem Jahresreiter der Karte «Noch offene Zahlungseingänge». Ihre Überschrift nennt das Jahr. Ist sie leer und hat das andere Jahr Einträge, bietet sie den Wechsel mit Betrag an. Ein Klick auf die Beschriftung in der Tabelle öffnet das erste Jahr mit Einträgen.

## Nachtrag 2026-12-06: graue Balken

Das Diagramm «Einnahmen und Ausgaben» unter «Monat für Monat» zeigt die offenen Aufträge mit Zahlungsdatum als dritte, graue Balkenreihe im Monat ihres Zahlungsdatums (Überfälliges im ersten Monat). Sie zählen weiterhin nirgends: nicht im Ergebnis kumuliert, nicht im Bankstand und nicht in der Monatstabelle.
