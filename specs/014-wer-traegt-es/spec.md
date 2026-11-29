# Feature Specification: Wer trägt es?

**Feature Branch**: `feature/wer-traegt-es`

**Created**: 2026-11-29

**Status**: Entwurf, Entscheide zur Durchsicht

**Input**: Auf der Seite Anschaffungen steht der Block «Belege ohne Entscheid» mit über hundert Einkäufen. Je Beleg gibt es drei Bedienelemente (Auftrag zuordnen, als Anschaffung erfassen, keine Anschaffung), und wer etwas einer Person belasten will, muss ein Formular mit Artikel, Menge und Rückgabefrist ausfüllen. Gewünscht ist: jeder Einkauf hat einen Träger, die Seite schlägt ihn vor, die Pflege ist so einfach wie möglich und Fehler lassen sich jederzeit sehen und korrigieren.

## Warum

Die Buchhaltung sagt, was gekauft wurde (das Konto). Das Steering braucht eine zweite Angabe, die in der Buchhaltung nicht steht: wer den Einkauf trägt.

- Kauft eine Person etwas für sich (Gerät, Material fürs Büro, Lizenz nur für sie), soll sie es allein tragen und nicht alle zusammen.
- Braucht ein Auftrag Ausgaben, sollen sie seinen Ertrag schmälern. Ein Auftrag mit gutem Umsatz und hohen Kosten soll als das sichtbar sein, was er ist.
- Alles andere tragen alle nach dem Schlüssel des Kostenblocks.

Die heutige Seite fragt stattdessen «Anschaffung ja oder nein?». Das vermischt die Frage der Buchhaltung mit der des Steerings und macht aus einem Klick ein Formular.

## Ausgangslage

- Ein Einkauf auf einem Kostenkonto ohne Entscheid bleibt im Kostenblock und wird schon heute von allen getragen. Offen sein heisst also nicht falsch sein; wichtig sind die Ausnahmen (Auftrag, Person).
- Kostenzeilen lassen sich Aufträgen zuordnen; der Auftrag zählt im Steering mit Ertrag minus zugeordneten Kosten.
- Einer Person belastet wird heute nur über eine Anschaffung mit Artikelliste.
- Ein Einkauf auf einem Anlagekonto (15 bis 17) ohne Anschaffung trägt niemand: die Abschreibung zählt bei keiner Person.
- Die Seite «Zuordnen» kennt bereits Vorschläge für Aufträge (Rechnung mit Auftrag, einziger offener Auftrag des Kunden, gleicher Buchungstext früher zugeordnet).

## Entscheide

| Frage | Entscheid |
|---|---|
| Die Frage | Je Beleg eine einzige: «Wer trägt es?» Antworten: ein Auftrag, eine Person, alle (allgemein). |
| Bedienung | Eine Auswahl je Beleg mit «Allgemein», den Personen und den Aufträgen. Daneben der Vorschlag mit einem Knopf zum Übernehmen. Die Knöpfe «Als Anschaffung erfassen» und «Keine Anschaffung» entfallen. |
| Einheit | Der Beleg (die Buchung) als Ganzes: alle seine noch offenen Zeilen bekommen denselben Träger. Wer einen Beleg aufteilen will, tut das wie heute auf der Buchung; solche Belege erscheinen als «aufgeteilt» mit Link dorthin. |
| Auftrag | Die offenen Kostenzeilen gehen ganz an den Auftrag (wie heute). Für Belege, die nur Anlagekonten haben, wird kein Auftrag angeboten. |
| Person | Gäld legt selbst eine Anschaffung an: ein Artikel mit dem Buchungstext, Datum und Nettobetrag des Belegs, die Person zu 100 %. Kein Formular. Artikel, Rückgabefrist und Garantie lassen sich danach wie heute ergänzen. |
| Allgemein, Kostenkonto | Der Beleg gilt als bestätigt allgemein und bleibt im Kostenblock (wie heute «Keine Anschaffung»). |
| Allgemein, Anlagekonto | Gäld legt eine Anschaffung an, die die Inhaber zu gleichen Teilen tragen (die Personen mit einem Auftragsanteil, wie beim Kostenblock ohne Schlüssel). Damit trägt jeder Kauf jemand. |
| Vorschlag, Reihenfolge | 1. ein für diesen Beleg hinterlegter Vorschlag (von aussen geschrieben, mit Begründung); 2. derselbe Träger wie beim letzten entschiedenen Beleg mit gleichem Konto und gleichem Buchungstext (ohne Zahlen und Daten); 3. der Name genau einer aktiven Person im Buchungstext: diese Person; 4. Kostenkonto in einem Kostenblock: allgemein. Belege nur auf Anlagekonten ohne Treffer in 1 bis 3 haben keinen Vorschlag. |
| Begründung | Jeder Vorschlag zeigt in einer Zeile, woher er kommt: die hinterlegte Begründung, «wie früher» oder «Name im Text» oder «Kostenblock». |
| Hinterlegte Vorschläge | Eigene Tabelle, ein Vorschlag je Beleg (Träger, Begründung bis 200 Zeichen, wer ihn schrieb). Schreiben und Löschen über die Schnittstelle. Ein Vorschlag ändert nichts an den Zahlen. |
| Nichts von selbst | Kein Vorschlag wird ohne Klick einer Person angewendet, auch nicht per Schnittstelle. |
| Reihenfolge der Liste | Oben «Zu klären»: Belege ohne Vorschlag und Belege, deren Vorschlag ein Auftrag oder eine Person ist. Darunter eingeklappt «Allgemein»: Belege mit Vorschlag allgemein, mit einem Knopf «Alle bestätigen», der Anzahl und Summe nennt und nachfragt. |
| Mehrfachauswahl | «Vorschläge der Ausgewählten übernehmen» und «Ausgewählte zuweisen …» (ein Träger für alle). |
| Übersicht | Unter der Liste «Zugewiesen» für das gewählte Jahr: alle entschiedenen Einkäufe, gruppiert nach Träger (je Auftrag, je Person, Allgemein) mit Summe je Gruppe, einklappbar, mit Suche. Auch was auf anderem Weg zugeordnet wurde (Buchung, Seite Zuordnen, Schnittstelle), steht hier. |
| Umbuchen | Jede Zeile der Übersicht hat dieselbe Auswahl. Ein anderer Träger löst die bisherige Zuweisung und setzt die neue, in einem Schritt. «Wieder offen» stellt den Beleg zurück in die Liste. Die Buchung selbst wird nie verändert. |
| Kontrolle | Eine Zeile über der Übersicht: Summe aller Einkäufe des Jahres = Aufträge + Personen + Allgemein + offen + aufgeteilt. Geht sie nicht auf, zeigt die Seite die Differenz rot. |
| Rückgängig | Nach jeder Zuweisung nennt die Meldung, was geschah, mit «Rückgängig» (stellt den Zustand davor wieder her, auch nach Mehrfachauswahl). |
| Sperren | Eine Anschaffung mit erfasster Rückgabe oder mit mehreren Artikeln wird nicht mit einem Klick umgebucht: die Seite verweist auf die Anschaffung. Ein Beleg mit Zeilen bei verschiedenen Trägern gilt als aufgeteilt und wird nur auf der Buchung geändert. |
| Protokoll | Zuweisen und Umbuchen stehen im Aktivitätsprotokoll (wer, wann, von wo nach wo), wie die übrigen Zuordnungen. |
| Rechte | Sehen wie die Seite Anschaffungen. Zuweisen und Umbuchen brauchen das Recht zum Zuordnen; einer Person belasten zusätzlich das Recht, Anschaffungen zu verwalten. |
| Ort | Der Block ersetzt «Belege ohne Entscheid» auf der Seite Anschaffungen. Die Seite «Zuordnen» bleibt, wie sie ist; beide zeigen denselben Stand. |
| Nicht Teil davon | Erträge zuordnen, Löhne, Beleg in einem Klick auf mehrere Träger teilen, Vorschläge durch ein Sprachmodell innerhalb von Gäld, rückwirkendes Ändern früherer Jahre in einem Zug. |

## US1 Einen Einkauf mit einem Klick zuweisen (P1)

Als Inhaberin sehe ich je offenen Einkauf einen Vorschlag und übernehme ihn mit einem Klick oder wähle selbst einen Träger.

**Abnahme**

1. Ein Beleg auf einem Kostenkonto, einer Person zugewiesen: Es gibt eine Anschaffung mit einem Artikel, Nettobetrag des Belegs, der Person zu 100 %. Im Steering steht der Betrag unter «Bezogen» dieser Person und nicht mehr im Kostenblock.
2. Derselbe Beleg, einem Auftrag zugewiesen: seine Kostenzeilen hängen am Auftrag, der Auftrag zählt um den Betrag weniger, der Kostenblock ebenso.
3. Derselbe Beleg, allgemein: er bleibt im Kostenblock und verschwindet aus der Liste.
4. Ein Beleg auf einem Anlagekonto, allgemein: eine Anschaffung, die die Inhaber zu gleichen Teilen tragen.
5. Ein Beleg nur auf Anlagekonten bietet keinen Auftrag an.
6. Nach jeder Zuweisung ist die Summe aller Töpfe im Steering gleich dem Ergebnis des Hauptbuchs wie zuvor; keine Buchung ist verändert.

## US2 Vorschläge (P1)

**Abnahme**

1. Ein hinterlegter Vorschlag geht allen anderen vor und zeigt seine Begründung.
2. Ohne hinterlegten Vorschlag gilt der Träger des letzten entschiedenen Belegs mit gleichem Konto und Buchungstext (Zahlen und Daten zählen nicht), ob Auftrag, Person oder allgemein.
3. Steht der Vor- oder Nachname genau einer aktiven Person im Buchungstext, ist sie der Vorschlag. Bei zwei Namen gibt es daraus keinen Vorschlag.
4. Ein Kostenkonto in einem Kostenblock ohne Treffer davor: allgemein.
5. Ein Vorschlag auf einen inaktiven Auftrag oder eine ausgetretene Person wird nicht gezeigt.
6. Ein Beleg mit Vorschlag Auftrag oder Person oder ohne Vorschlag steht unter «Zu klären», die übrigen unter «Allgemein».
7. «Alle bestätigen» wendet nur Vorschläge «allgemein» an und nur nach Rückfrage mit Anzahl und Summe.

## US3 Übersicht und Umbuchen (P1)

**Abnahme**

1. Die Übersicht zeigt jeden entschiedenen Einkauf des Jahres genau einmal bei seinem Träger, mit Summe je Träger.
2. Ein Einkauf, von einer Person auf einen Auftrag umgebucht: die Anschaffung ist weg, die Kostenzeilen hängen am Auftrag, das Steering folgt.
3. Von einem Auftrag auf allgemein, von allgemein auf eine Person, und jede andere Richtung: je ein Schritt, Ergebnis wie bei einer frischen Zuweisung.
4. «Wieder offen» löst die Zuweisung; der Beleg steht wieder in der Liste.
5. Eine Anschaffung mit Rückgabe oder mehreren Artikeln lässt sich hier nicht umbuchen; die Seite sagt warum und verlinkt sie.
6. Die Kontrollzeile geht auf; ein Test baut jeden Fall (Auftrag, Person, allgemein, offen, aufgeteilt) und prüft die Summe.
7. «Rückgängig» nach einer Zuweisung oder Umbuchung stellt Träger und Liste wieder her.

## US4 Vorschläge von aussen (P2)

Ein Programm mit Zugangsschlüssel liest die offenen Einkäufe und hinterlegt je Beleg einen Vorschlag mit Begründung.

**Abnahme**

1. `GET /api/v1/acquisitions/unassigned` liefert je Beleg zusätzlich den geltenden Vorschlag (Träger, Quelle, Begründung).
2. `PUT /api/v1/acquisitions/unassigned/{Buchung}/suggestion` mit Träger (`general`, `project_id` oder `employee_id`) und `reason` legt den Vorschlag an oder ersetzt ihn; `DELETE` entfernt ihn.
3. Ein Vorschlag auf einen fremden oder inaktiven Auftrag, eine fremde Person oder einen nicht offenen Beleg wird abgelehnt (422).
4. Das Schreiben eines Vorschlags ändert keine Zuordnung, keine Anschaffung und keine Zahl im Steering.
5. Ist der Beleg entschieden, wird sein hinterlegter Vorschlag gelöscht.

## Technische Leitplanken

- Bestehende Bausteine nutzen: Zuordnen von Zeilen (`LineAllocationService`), Anschaffungen mit Personenanteilen (`AcquisitionService`), bestätigt allgemein (`acquisition_skips`), offene Einkäufe (`AcquisitionReceiptCheckService::unassigned`), Textschlüssel der bestehenden Vorschläge.
- Eine Migration: Tabelle der hinterlegten Vorschläge. Bestehende Daten bleiben unberührt.
- Ein Dienst entscheidet für jeden Beleg, welchen Träger er heute hat (Auftrag, Person, allgemein, offen, aufgeteilt). Liste, Übersicht, Kontrollzeile und Umbuchen lesen nur von dort.
- Zuweisen und Umbuchen laufen je in einer Transaktion.
- Kein Kunden- oder Lieferantenname in Code, Tests oder Texten.
