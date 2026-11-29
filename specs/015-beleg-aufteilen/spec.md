# Feature Specification: Beleg aufteilen

**Feature Branch**: `feature/beleg-aufteilen`

**Created**: 2026-11-29

**Status**: Entwurf, Entscheide zur Durchsicht

**Input**: Mit Spec 014 hat jeder Einkauf genau einen Träger: einen Auftrag, eine Person oder alle. Eine Sammelbestellung enthält aber oft Dinge für verschiedene Träger, zum Beispiel Material für einen Auftrag, ein Gerät für eine Person und Büromaterial für alle. Gewünscht ist: einen Beleg in Positionen aufteilen, jede Position mit ihrem eigenen Träger. Die Positionen tippt man in einem Dialog ein, oder ein Vorschlag (aus dem Beleg gelesen, von aussen über die Schnittstelle geschrieben) füllt sie vor.

## Warum

Ein Beleg mit Positionen für verschiedene Träger lässt sich heute nur ganz einem Träger geben. Das ist bei jeder Wahl falsch: Der Auftrag trägt das Büromaterial mit, oder die Person trägt das Auftragsmaterial, oder alle tragen das Gerät der Person. Der Umweg über die Buchung (Kostenzeile prozentual auf Aufträge verteilen) kennt keine Personen und verliert die Texte. Belege mit mehreren Artikeln sind seit Spec 014 sogar ganz gesperrt.

## Ausgangslage

- Ein Einkauf hat Zeilen auf Kostenkonten (4, 6) und auf Anlagekonten (15 bis 17), dazu Vorsteuer und Zahlung.
- Ein Auftrag trägt einen Teil einer Kostenzeile über eine Zuordnung mit Prozentanteil. Eine Zeile darf teilweise zugeordnet sein; was nicht zugeordnet ist, bleibt im Kostenblock. Je Zeile darf jeder Auftrag nur einmal vorkommen.
- Eine Person trägt etwas über eine Anschaffung (Artikel mit Nettobetrag und Personenanteilen). Anschaffungen hängen am Beleg, nicht an einer Zeile. Das Steering zieht ihre Summe (ohne den Teil auf Anlagekonten) von den Kostenzeilen des Belegs ab, Zeile für Zeile.
- Spec 014 leitet den Träger eines Belegs aus Zuordnungen, Anschaffungen und dem Vermerk «bestätigt allgemein» ab. Ein Beleg mit verschiedenen Trägern gilt als «aufgeteilt» und ist gesperrt.
- Heute gibt es Belege mit mehreren Artikeln (aus der Zeit vor Spec 014), teils mit zwei Personen je Artikel.
- Die Belege selbst liegen als Link (`document_url`) an der Buchung, meist in einem Cloudspeicher. Gäld liest sie nicht.

## Entscheide

| Frage | Entscheid |
|---|---|
| Ansatz | Positionen als eigene Liste je Beleg (Text, Betrag, Konto, Träger). Gäld leitet daraus die Zuordnungen und Anschaffungen selbst ab. Die Buchung wird nie verändert. Verworfen: Positionen nur in Prozentanteile umrechnen und vergessen (Texte gehen verloren, Rundungsbeträge beim erneuten Öffnen, kein Platz für Vorschläge); die Buchung in Zeilen teilen (ändert die Buchhaltung, MWST, abgeschlossene Quartale). |
| Einstieg | In der Auswahl «Wer trägt es?» jedes Belegs, offen oder zugewiesen, steht zuoberst «Aufteilen …». Es öffnet den Dialog. Ein aufgeteilter Beleg hat in der Übersicht stattdessen «Aufteilung bearbeiten …». |
| Dialog | Kopf: Datum, Text, Link zum Beleg, Betrag brutto und netto, MWST-Satz. Darunter eine Tabelle mit Zeilen: Text, Betrag, Konto (nur wenn der Beleg mehrere Einkaufskonten hat), Träger (dieselbe Auswahl wie in Spec 014). «Position hinzufügen», Zeile löschen. Unten «Verteilt CHF x von CHF y, offen CHF z», je Konto, wenn es mehrere gibt. Speichern erst, wenn nichts mehr offen ist. |
| Betrag | Eingegeben wird der Betrag, wie er auf dem Beleg steht, also inklusive MWST. Gäld rechnet ihn anteilig in netto um (Nettobetrag des Kontos mal Position durch Brutto des Kontos). Die letzte Position eines Kontos bekommt die Rundungsdifferenz, damit die Nettobeträge eines Kontos genau seinen Nettobetrag ergeben. Bei einem Beleg ohne MWST sind brutto und netto gleich. |
| Brutto je Konto | Hat ein Beleg mehrere Einkaufskonten, verteilt Gäld das Brutto des Belegs anteilig auf die Konten (Rundungsdifferenz auf das letzte Konto). Der Dialog zeigt diese Zielwerte je Konto. Haben die Konten verschiedene MWST-Sätze, stimmen die Zielwerte nicht mit dem Beleg überein: Die Zielwerte lassen sich deshalb im Dialog ändern, solange sie zusammen das Brutto des Belegs ergeben. Das Brutto des Belegs ist, was er über Bank, Kasse oder Kreditkarte bezahlt (wie in Spec 014). |
| Versand, Gebühren | Sind gewöhnliche Positionen mit eigenem Träger. |
| Rabatt | Keine negativen Positionen. Ein Rabatt wird in die Beträge der betroffenen Positionen eingerechnet. Der Dialog sagt das in einer Zeile. |
| Anzahl | Mindestens 2, höchstens 50 Positionen. Eine Position allein ist die gewöhnliche Zuweisung aus Spec 014. |
| Auftrag | Die Positionen eines Auftrags auf einem Konto werden zu einer Zuordnung je Kostenzeile mit dem Anteil, der genau ihren Nettobetrag ergibt (vier Nachkommastellen; Gäld wählt den Anteil so, dass die Rundung den Betrag auf den Rappen trifft). Hat ein Konto mehrere Kostenzeilen, füllt Gäld sie der Reihe nach. Für Positionen auf einem Anlagekonto wird kein Auftrag angeboten (wie Spec 014). |
| Person | Je Position eine Anschaffung: Artikel ist der Text der Position, Datum und Lieferant wie beim Beleg, Brutto und Netto der Position, die Person zu 100 %. |
| Allgemein, Kostenkonto | Nichts wird angelegt; der Betrag bleibt im Kostenblock. |
| Allgemein, Anlagekonto | Je Position eine Anschaffung, die die Inhaber zu gleichen Teilen tragen (wie Spec 014). |
| Bestehende Artikel | Beim erneuten Speichern behält eine Position ihre Anschaffung, solange sie bei einer Person oder allgemein auf einem Anlagekonto bleibt: Text, Beträge und Personen werden nachgeführt, Kategorie, Rückgabefrist, Garantie, Notizen und Status bleiben. Eine entfernte oder zu Auftrag oder Kostenblock gewechselte Position verliert ihre Anschaffung. |
| Alte Belege mit mehreren Artikeln | Öffnet man einen solchen Beleg im Dialog, steht jeder Artikel als Position darin, mit seinem Bruttobetrag (ohne Brutto: netto mal Brutto durch Netto des Belegs): eine Person zu 100 % wird diese Person, die Inhaber zu gleichen Teilen werden «allgemein». Zuordnungen der Kostenzeilen zu Aufträgen kommen als eigene Positionen dazu, der Rest des Belegs als Position «Rest», allgemein. War ein Betrag bisher doppelt gezählt (Artikel und Auftrag für dasselbe), ist im Dialog zu viel verteilt, und erst nach der Korrektur lässt sich speichern. Bei mehreren Einkaufskonten hat ein alter Artikel kein Konto; im Dialog muss es gewählt werden. Menge und Stückpreis bleiben, der Stückpreis folgt dem neuen Nettobetrag. Beim Speichern rechnet Gäld die Nettobeträge neu aus dem Brutto; Abweichungen von wenigen Rappen gegenüber dem alten Artikel sind gewollt. Artikel mit anderen Anteilen (zum Beispiel 70/30) bleiben gesperrt, die Seite verweist auf die Anschaffung. |
| Träger in der Übersicht | Ein aufgeteilter Beleg steht in der Übersicht bei jedem seiner Träger, mit der Summe seiner Positionen dort und dem Hinweis «Teil von CHF …», auf dem richtigen Konto. Die Kontrollzeile zählt diese Teile zu Aufträgen, Personen und Allgemein. «aufgeteilt» bleibt nur für Belege, die auf der Buchung selbst verteilt wurden und keine Positionen haben. |
| Erstes Aufteilen | «Aufteilen …» geht bei jedem Einkauf, der nicht gesperrt ist. Der Dialog beginnt mit dem heutigen Stand: ein offener Beleg mit einer leeren Zeile über den ganzen Betrag; ein Beleg mit einem Träger mit einer Position über den ganzen Betrag mit diesem Träger (eine bestehende Anschaffung bleibt an dieser Position, mit allen Angaben); ein auf der Buchung verteilter Beleg mit je einer Position pro Auftrag oder Person in seinen Zuordnungen und dem Rest als «allgemein». Lässt sich der heutige Stand so nicht abbilden, bleibt der Beleg gesperrt mit Verweis auf die Buchung. |
| Wieder ganz | Im Dialog «Aufteilung aufheben»: Positionen, ihre Zuordnungen und Anschaffungen werden gelöst, der Beleg ist wieder offen. Danach geht die gewöhnliche Zuweisung. |
| Rückgängig | Nach jedem Speichern und nach «Aufteilung aufheben» nennt die Meldung «Rückgängig». Gäld merkt sich den Stand davor (Positionen, Zuordnungen der Kostenzeilen, Anschaffungen mit allen Angaben und Personen, Vermerk «bestätigt allgemein») im Aktivitätsprotokoll und stellt ihn genau so wieder her. Hat sich der Beleg seit dem Speichern anders verändert, lehnt Gäld das Rückgängig ab und sagt warum. |
| Vorschlag von aussen | Über die Schnittstelle lassen sich für einen offenen Beleg Positionen als Entwurf hinterlegen (Text, Betrag brutto, Konto falls nötig, Träger, Begründung je Beleg, wer ihn schrieb). Ein Entwurf ändert nichts an den Zahlen. In der Liste «Zu klären» steht dann als Vorschlag «Aufteilen in n Positionen» mit «Prüfen»; das öffnet den Dialog vorausgefüllt, gespeichert wird erst dort. Ein Entwurf verdrängt einen hinterlegten Vorschlag aus Spec 014 für denselben Beleg und umgekehrt. |
| Gültigkeit eines Entwurfs | Ein Entwurf darf um bis zu CHF 0.05 vom Beleg abweichen (Lesefehler); der Dialog zeigt die Abweichung und lässt erst speichern, wenn sie verteilt ist. Ein Träger, der nicht mehr gilt (inaktiver Auftrag, ausgetretene Person, Auftrag auf Anlagekonto), wird im Dialog leer vorgeschlagen und muss gewählt werden. |
| Rückgabe | Hat ein Artikel einer Aufteilung eine erfasste Rückgabe (ganz oder teilweise), ist der Beleg gesperrt wie in Spec 014, mit Verweis auf die Anschaffung. Positionen folgen einer Rückgabe nicht. |
| Steering bei mehreren Konten | Das Steering zieht Anschaffungen wie bisher Zeile für Zeile von den Kostenzeilen des Belegs ab, ohne das Konto der Position zu kennen. Liegen die Konten eines aufgeteilten Belegs in verschiedenen Kostenblöcken, kann eine Person-Position deshalb den falschen Block entlasten. Summen je Person, je Auftrag und gesamt stimmen trotzdem. Das ist bei wenigen Belegen der Fall und wird hier nicht gelöst. |
| Stornierte Belege | Lassen sich nicht aufteilen. Wird ein aufgeteilter Beleg storniert, verhält er sich wie in Spec 014 (wieder öffnen löst alles). |
| Sperre | Speichern sperrt den Beleg wie das Zuweisen in Spec 014 und prüft danach erneut, ob Beträge und Konten noch stimmen. Hat sich die Buchung inzwischen geändert (andere Beträge oder Konten), lehnt Gäld ab und der Dialog sagt, dass der Beleg neu geladen werden muss. |
| Protokoll | Aufteilen, Bearbeiten und Aufheben stehen im Aktivitätsprotokoll mit den Positionen davor und danach. |
| Rechte | Wie Spec 014: Aufteilen braucht das Recht zum Zuordnen, Positionen bei Personen oder auf Anlagekonten zusätzlich das Recht, Anschaffungen zu verwalten. Entwürfe schreiben braucht einen Zugangsschlüssel mit Schreibrecht. |
| Ort | Seite Anschaffungen, Block «Wer trägt es?». Die Buchungsseite und die Seite «Zuordnen» zeigen die abgeleiteten Zuordnungen wie bisher; ändert jemand dort eine Zuordnung oder Anschaffung eines aufgeteilten Belegs, merkt Gäld beim Anzeigen, dass sie nicht mehr zu den Positionen passt: Der Beleg steht dann als «aufgeteilt» mit dem Hinweis «Aufteilung passt nicht mehr zur Buchung», und «Aufteilung bearbeiten …» stellt sie aus den Positionen wieder her oder lässt sie ändern. Positionen werden nie von selbst gelöscht. |
| Nicht Teil davon | Beleg in Gäld lesen (Texterkennung, Abruf aus dem Cloudspeicher), Menge und Stückpreis je Position, negative Positionen, Erträge aufteilen, mehrere Belege auf einmal aufteilen. |

## US1 Einen Beleg im Dialog aufteilen (P1)

Als Inhaberin öffne ich bei einer Sammelbestellung «Aufteilen …», tippe die Positionen mit Betrag und Träger ein und speichere.

**Abnahme**

1. Ein Beleg CHF 108.10 brutto (100.00 netto, 8.1 %) auf einem Kostenkonto, aufgeteilt in 54.05 Auftrag A, 32.43 Person P, 21.62 allgemein: Die Kostenzeile hat eine Zuordnung zu A mit 50 %, es gibt eine Anschaffung für P über 30.00 netto, 20.00 bleiben im Kostenblock. Im Steering zählt A um 50.00 weniger, P hat 30.00 mehr unter «Bezogen», der Kostenblock 20.00.
2. Zwei Positionen desselben Auftrags auf demselben Konto ergeben eine einzige Zuordnung mit der Summe.
3. Nettobeträge mit Rundung (zum Beispiel drei Positionen von je CHF 10.00 brutto auf einem Beleg von CHF 30.00 brutto, 27.76 netto): Die Nettobeträge sind 9.25, 9.25 und 9.26, ergeben zusammen genau 27.76, und jede Zuordnung trifft ihren Betrag im Steering auf den Rappen.
4. Ein Beleg mit Kostenkonto und Anlagekonto: Positionen auf dem Anlagekonto bieten keinen Auftrag an; allgemein dort ergibt eine Anschaffung der Inhaber zu gleichen Teilen.
5. Speichern ist nicht möglich, solange etwas offen ist, eine Position keinen Träger hat, ein Betrag nicht positiv ist oder weniger als zwei Positionen da sind.
6. Nach dem Speichern ist die Summe aller Töpfe im Steering gleich dem Ergebnis des Hauptbuchs wie zuvor; keine Buchung ist verändert.
7. «Rückgängig» nach dem ersten Aufteilen stellt den vorherigen Träger her und entfernt Positionen, Zuordnungen und Anschaffungen der Aufteilung.

## US2 Aufteilung ansehen und ändern (P1)

**Abnahme**

1. Ein aufgeteilter Beleg steht in der Übersicht bei jedem Träger auf dem richtigen Konto mit seinem Teil und «Teil von CHF …». Die Kontrollzeile geht auf und zählt die Teile bei Aufträgen, Personen und Allgemein.
2. «Aufteilung bearbeiten …» öffnet den Dialog mit den gespeicherten Positionen, Beträgen und Trägern.
3. Eine Position von Person P auf Person Q geändert: dieselbe Anschaffung, nun bei Q, Rückgabefrist und Garantie unverändert.
4. Eine Position von Person P auf einen Auftrag geändert: die Anschaffung ist weg, die Zuordnung des Auftrags wächst um den Betrag.
5. «Aufteilung aufheben» macht den Beleg wieder offen ohne Zuordnungen und Anschaffungen der Aufteilung.
6. Ein alter Beleg mit drei Artikeln für zwei Personen öffnet sich mit drei Positionen und, falls etwas übrig ist, einer Position «Rest». Ein Beleg mit einem Artikel zu 70/30 bleibt gesperrt mit Verweis auf die Anschaffung.
7. Wird eine Zuordnung eines aufgeteilten Belegs auf der Buchung geändert, steht er als «aufgeteilt» mit dem Hinweis «Aufteilung passt nicht mehr zur Buchung»; seine Positionen bleiben, und Speichern im Dialog stellt Zuordnungen und Anschaffungen wieder aus ihnen her.

## US3 Entwürfe von aussen (P2)

Ein Programm mit Zugangsschlüssel liest einen offenen Beleg, erkennt seine Positionen und hinterlegt sie als Entwurf.

**Abnahme**

1. `PUT /api/v1/acquisitions/unassigned/{Buchung}/positions` mit `positions` (je `text`, `amount` brutto, `account` falls der Beleg mehrere Einkaufskonten hat, `carrier` wie in Spec 014: `general`, `job:<id>`, `person:<uuid>`) und `reason` legt den Entwurf an oder ersetzt ihn; `DELETE` entfernt ihn.
2. `GET /api/v1/acquisitions/unassigned` liefert je Beleg den Entwurf mit, falls einer besteht.
3. Abgelehnt (422): Beleg nicht offen oder storniert, weniger als 2 oder mehr als 50 Positionen, Betrag nicht positiv, Summe weicht um mehr als CHF 0.05 vom Brutto ab, Konto gehört nicht zum Beleg, Träger fremd oder ungültig.
4. Ein Entwurf ändert keine Zuordnung, keine Anschaffung und keine Zahl im Steering.
5. In «Zu klären» steht der Beleg mit dem Vorschlag «Aufteilen in n Positionen», Begründung und Autor; «Prüfen» öffnet den Dialog vorausgefüllt. «Vorschläge der Ausgewählten übernehmen» und «Alle bestätigen» wenden einen Entwurf nie an.
6. Wird der Beleg entschieden (aufgeteilt oder als Ganzes zugewiesen), ist der Entwurf weg.

## Technische Leitplanken

- Eine Migration: Tabelle der Positionen je Beleg mit Reihenfolge, Text, Brutto, Netto, Konto, Träger (Auftrag, Person oder allgemein), Stand (Entwurf oder gespeichert), Verweis auf die Anschaffung, Begründung und Autor für Entwürfe. Bestehende Daten bleiben unberührt.
- Bestehende Bausteine nutzen: `PurchaseCarrierService` (Träger, Sperren, Übersicht, Kontrolle), `LineAllocationService` (Zuordnungen, `splitAmount` für die Rappenprüfung), `AcquisitionService` (Anschaffungen mit Personen), `Carrier`, Inhaber aus `PurchaseCarrierService::owners`.
- Ein eigener Dienst rechnet Positionen in Zuordnungen und Anschaffungen um und schreibt sie in einer Transaktion mit Sperre auf den Beleg. Er ist der einzige Ort, der Positionen speichert.
- `PurchaseCarrierService` erkennt Belege mit gespeicherten Positionen und liefert für sie je Träger und Konto den Teil, damit Übersicht und Kontrolle sie verteilt zeigen.
- Das Steering rechnet weiter nur aus Zuordnungen und Anschaffungen; es kennt keine Positionen.
- Kein Kunden-, Lieferanten- oder Personenname in Code, Tests oder Texten.
