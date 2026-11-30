# Feature Specification: Beleg aufteilen (Träger je Buchungszeile)

**Feature Branch**: `feature/beleg-aufteilen`

**Created**: 2026-11-29, umgeschrieben 2026-11-30

**Status**: Entwurf, Entscheide zur Durchsicht

**Input**: Mit Spec 014 hat jeder Einkauf genau einen Träger: einen Auftrag, eine Person oder alle. Eine Sammelbestellung enthält aber oft Dinge für verschiedene Träger, zum Beispiel ein Gerät für eine Person, Material für einen Auftrag und Büromaterial für alle. Gewünscht ist, solche Belege in Positionen aufzuteilen, jede mit ihrem eigenen Träger. Aufgeteilt wird bei der Erfassung: Jede Position wird eine eigene Zeile der Buchung, mit eigenem Text und eigenem Konto. «Wer trägt es?» arbeitet dafür je Zeile statt je Beleg.

## Warum

- Ein Beleg mit Positionen für verschiedene Träger lässt sich heute nur ganz einem Träger geben. Das ist bei jeder Wahl falsch.
- Wird bei der Erfassung aufgeteilt, wird auch die Buchhaltung richtig: Das Gerät steht auf dem Anlagekonto, die Kabel auf Material, das Papier auf Büromaterial. Es gibt keine zweite Liste neben der Buchung, die mit ihr übereinstimmen müsste.

## Ausgangslage

- Die Einkäufe werden als Buchungen erfasst, von Hand oder über die Schnittstelle. Eine Buchung kann mehrere Zeilen haben, jede mit Konto, Betrag, Text und Zuordnungen (Auftrag und/oder Person, mit Anteil).
- Spec 014 gibt einem Beleg als Ganzem einen Träger. Ein Beleg, dessen Zeilen bei verschiedenen Trägern sind, gilt als «aufgeteilt» und ist gesperrt.
- Einer Person wird ein Einkauf über eine Anschaffung belastet. Anschaffungen hängen am Beleg, nicht an einer Zeile. Das Steering zieht ihre Summe (ohne den Teil auf Anlagekonten) Zeile für Zeile von den Kostenzeilen des Belegs ab. Hat ein Beleg eine Anschaffung, zählt eine Zuordnung einer Zeile zu einer Person nicht (damit nichts doppelt zählt).
- Seit `.218` zeigt die Übersicht «Zugewiesen» je Träger eine Ebene je Konto.
- In einem abgerechneten MWST-Quartal lassen sich Beträge und Konten einer Buchung nicht mehr direkt ändern, nur über eine Korrekturbuchung.

## Ansätze

| Ansatz | Was er bedeutet | Entscheid |
|---|---|---|
| A. Positionen als eigene Liste je Beleg | Positionen mit Text, Betrag und Träger neben der Buchung; Gäld leitet Prozentanteile und Artikel daraus ab. | Verworfen (Rücksprache 2026-11-30): Die Buchhaltung bliebe auf einem Konto, und eine zweite Liste müsste dauernd mit der Buchung übereinstimmen (Rundung, brutto in netto, Änderungen an der Buchung). |
| B. Aufteilen bei der Erfassung, Träger je Zeile | Jede Position wird eine Zeile der Buchung. «Wer trägt es?» kennt Träger je Zeile. | **Gewählt.** |

Innerhalb von B, wie eine Zeile einer Person belastet wird:

| Variante | Entscheid |
|---|---|
| Zuordnung der Zeile zur Person (ohne Auftrag) | Verworfen: keine Artikelliste mit Rückgabefrist und Garantie, und auf einem Beleg mit Anschaffung würde sie heute nicht zählen. |
| Anschaffung, die an der Zeile hängt | **Gewählt** (Entscheid Claude): gleich wie Spec 014 für ganze Belege, mit Artikel, Rückgabefrist und Garantie. |

## Entscheide

| Frage | Entscheid |
|---|---|
| Einheit | Die Einkaufszeile: eine Zeile im Soll auf einem Kostenkonto (4, 6) oder Anlagekonto (15 bis 17) eines bezahlten Belegs (wie in Spec 014). Ein Beleg mit einer einzigen Einkaufszeile verhält sich genau wie heute. |
| Liste «Zu klären» | Ein Beleg mit mehreren offenen Einkaufszeilen steht als eine Zeile mit «n Positionen» und lässt sich aufklappen. Zugeklappt gibt die Auswahl allen seinen offenen Zeilen denselben Träger (wie heute). Aufgeklappt hat jede Zeile ihre eigene Auswahl, mit dem Text der Zeile (ohne Text der Buchungstext) und ihrem Konto. |
| Übersicht «Zugewiesen» | Jede Einkaufszeile steht bei ihrem Träger auf ihrem Konto, mit dem Text der Zeile und dem Beleg dazu. Hat der Beleg weitere Zeilen, steht «Teil von CHF …» (Netto des ganzen Belegs). Umbuchen wirkt auf die eine Zeile. |
| Auftrag | Die Zeile bekommt eine Zuordnung zum Auftrag zu 100 %. Für Zeilen auf Anlagekonten wird kein Auftrag angeboten. |
| Person | Gäld legt eine Anschaffung an, die an der Zeile hängt: Artikel ist der Text der Zeile (sonst der Buchungstext), Nettobetrag der Zeile, die Person zu 100 %. |
| Allgemein, Kostenkonto | Die Zeile bleibt im Kostenblock. Der Vermerk «bestätigt allgemein» gilt neu je Zeile. |
| Allgemein, Anlagekonto | Eine Anschaffung an der Zeile, die die Inhaber zu gleichen Teilen tragen (wie Spec 014). |
| Steering | Eine Anschaffung, die an einer Zeile hängt, entlastet genau diese Zeile. Anschaffungen ohne Zeile (alle bisherigen) wirken wie heute auf den ganzen Beleg. Die Regel «Anschaffung vorhanden: Zuordnung zu einer Person zählt nicht» gilt je Zeile für Anschaffungen an der Zeile und für den ganzen Beleg nur noch bei Anschaffungen ohne Zeile. Eine Zeile hat nie zugleich eine Anschaffung und eine Zuordnung zu einer Person: Zuweisen löst das andere, die Schnittstelle lehnt es ab (422). Summen je Auftrag, je Person und gesamt bleiben für alle bestehenden Belege unverändert; ein Test prüft das. |
| Gesperrte Zeile | Eine Zeile mit mehreren Zuordnungen (zum Beispiel 30 % Auftrag A, 70 % Auftrag B) gilt als «aufgeteilt» und wird auf der Buchung geändert, wie heute. Ein Beleg mit Anschaffungen ohne Zeile und mehreren Einkaufszeilen oder mehreren Artikeln bleibt als Ganzes gesperrt wie heute, mit Verweis auf die Anschaffung. |
| Bestehende Belege, eine Anschaffung | Ein Beleg mit genau einer Einkaufszeile und einer Anschaffung ohne Zeile verhält sich wie heute. Gäld verknüpft beim nächsten Umbuchen nichts nachträglich. |
| Buchung ändern | Wird eine Buchung geändert und ihre Zeilen neu aufgebaut, folgt die Anschaffung ihrer Zeile auf dieselbe Weise wie die Zuordnungen (gleiches Konto, Seite und Betrag, sonst die einzige Zeile auf demselben Konto). Ist der Nachfolger unklar, lehnt Gäld die Änderung ab und nennt die Anschaffung, die zuerst gelöst oder an eine andere Zeile gehängt werden muss (Entscheid Claude: lieber ablehnen als falsche Zahlen im Steering). |
| Anschaffung an eine Zeile hängen | Eine bestehende Anschaffung lässt sich an eine Einkaufszeile ihres Belegs hängen oder davon lösen, im Formular der Anschaffung (Auswahl «Zeile», nur bei Belegen mit mehreren Einkaufszeilen) und über die Schnittstelle (`transaction_line_id` beim Ändern einer Anschaffung). Ebenso lässt sie sich an einen anderen Beleg hängen. So behalten bestehende Artikel Rückgabefrist und Garantie, wenn ihr Beleg aufgeteilt wird. |
| Vorschläge | Wie Spec 014, aber je Zeile: für Verlauf und Kostenblock zählen Konto und Text der Zeile (ohne Text der Buchungstext); der Name einer Person im Text der Zeile oder der Buchung. Ein hinterlegter Vorschlag gilt für den ganzen Beleg oder, mit Angabe der Zeile, für eine Zeile. |
| Erfassen über die Schnittstelle | `POST /api/v1/journal-entries`: Zeilen tragen wie heute Text und Zuordnungen. Neu darf ein Artikel in `acquisitions[]` mit `line` (Nummer der Zeile in der Anfrage, ab 0) angeben, an welcher Zeile er hängt; dann muss sein Nettobetrag dem der Zeile entsprechen. Ohne `line` wie heute. `line` gibt es nur in der ausführlichen Form mit Soll und Haben je Zeile, nicht in der Kurzform mit Brutto und MWST-Code. `no_acquisition: true` darf neu zusammen mit `acquisitions[]` stehen und heisst dann: Kostenzeilen ohne Zuordnung und ohne Artikel sind bestätigt allgemein. Zeilen auf Anlagekonten ohne Artikel bleiben offen. |
| Erfassen von Hand | Das Buchungsformular bleibt, wie es ist: mehrere Zeilen mit Text und Konto. Die Träger werden danach in «Wer trägt es?» gesetzt. |
| Aufteilen auf Auftrag | Claude teilt einen Beleg nur auf, wenn die Inhaberin es für einen bestimmten Beleg verlangt. Ablauf: Claude liest den Beleg, zeigt die Positionen mit Konto, Betrag und Träger im Chat, und bucht erst nach dem OK. Kein Vorschlag zum Aufteilen kommt von selbst, weder in Gäld noch über die Schnittstelle. |
| Bestehende Belege aufteilen | Ist die Periode offen, ändert Claude die Buchung direkt (Zeilen statt einer Zeile, Beträge und MWST unverändert). Ist das MWST-Quartal abgerechnet, geht es nur mit Storno und neuer Buchung; Claude fragt vorher. Bestehende Anschaffungen hängt Claude danach an ihre Zeile (bei Storno an die Zeile der neuen Buchung), bestehende Zuordnungen und der Vermerk «bestätigt allgemein» werden je Zeile neu gesetzt. Passt ein Artikel zu keiner Position, fragt Claude. Nach dem Aufteilen zeigt die Kontrollzeile keine Differenz und kein Betrag zählt doppelt; Claude prüft das und meldet es. |
| Netto je Zeile | Jede Zeile trägt ihren Nettobetrag; die Vorsteuer bleibt eine eigene Zeile wie heute. Bei Positionen mit Preisen inklusive MWST rechnet, wer erfasst, netto aus; Rundungsdifferenzen gehen auf die grösste Position. |
| Kontrolle | Die Kontrollzeile summiert Einkaufszeilen statt Belege und geht weiterhin auf: Aufträge + Personen + Allgemein + offen + aufgeteilt = alle Einkäufe. |
| Rückgängig | Wie Spec 014, je Zeile. |
| Protokoll | Wie Spec 014, mit der Zeile. |
| Rechte | Wie Spec 014. |
| Nicht Teil davon | Ein Dialog zum Aufteilen in Gäld, Beleg in Gäld lesen, Positionen neben der Buchung, automatisches Verknüpfen bestehender Anschaffungen mit Zeilen, Erträge. |

## US1 Träger je Zeile (P1)

Als Inhaberin sehe ich bei einem Beleg mit mehreren Zeilen jede Position mit Text, Konto und Betrag und gebe jeder ihren Träger.

**Abnahme**

1. Ein Beleg mit drei Zeilen (Anlagekonto 1'200, Material 80, Büromaterial 20): Die Zeile auf dem Anlagekonto geht an Person P, Material an Auftrag A, Büromaterial bleibt allgemein. Es gibt eine Anschaffung für P über 1'200 an dieser Zeile, die Materialzeile hängt zu 100 % an A, die Büromaterialzeile bleibt im Kostenblock. Im Steering hat P 1'200 mehr unter «Bezogen», A zählt 80 weniger, der Kostenblock trägt 20.
2. Zugeklappt mit einem Träger für alle: alle offenen Zeilen bekommen ihn, wie in Spec 014.
3. Eine Zeile auf einem Anlagekonto bietet keinen Auftrag an.
4. Eine Person auf einer Kostenzeile: Anschaffung an der Zeile, und der Kostenblock trägt genau diese Zeile nicht mehr, die übrigen Zeilen unverändert.
5. Eine Zeile mit 30/70 auf zwei Aufträge ist gesperrt mit Verweis auf die Buchung.
6. Nach jeder Zuweisung ist die Summe aller Töpfe im Steering gleich dem Ergebnis des Hauptbuchs wie zuvor; keine Buchung ist verändert.

## US2 Übersicht und Umbuchen je Zeile (P1)

**Abnahme**

1. Jede Einkaufszeile steht in «Zugewiesen» genau einmal, bei ihrem Träger auf ihrem Konto, mit Text und «Teil von CHF …», wenn der Beleg mehrere Zeilen hat.
2. Eine Zeile von Person P auf Auftrag A umgebucht: ihre Anschaffung ist weg, die Zeile hängt an A; die anderen Zeilen des Belegs bleiben, wie sie waren.
3. «Wieder offen» für eine Zeile stellt nur sie zurück in «Zu klären».
4. Die Kontrollzeile geht auf; ein Test baut Belege mit einer und mit mehreren Zeilen in allen Fällen und prüft die Summe.
5. «Rückgängig» nach einer Zuweisung oder Umbuchung stellt die betroffenen Zeilen wieder her.

## US3 Steering und Bestand (P1)

**Abnahme**

1. Für einen Bestand aus Belegen mit Anschaffungen ohne Zeile, Zuordnungen zu Personen und Aufträgen ergeben Steering, Kostenblöcke und Personen vor und nach der Änderung dieselben Zahlen.
2. Ein Beleg mit einer Anschaffung an der Anlagezeile und einer Zuordnung einer Kostenzeile zu einer Person: beide zählen bei ihren Personen, nichts doppelt.
3. Eine Buchung mit Anschaffung an einer Zeile wird geändert (Text, Datum, eine andere Zeile neu): die Anschaffung hängt danach an der Nachfolgezeile. Ist der Nachfolger nicht eindeutig, wird die Änderung abgelehnt mit dem Namen der Anschaffung.
4. Eine Zeile mit Anschaffung und eine Zuordnung derselben Zeile zu einer Person kommen nie zusammen vor; Zuweisen einer Person auf eine Zeile mit Personenzuordnung ersetzt diese.

## US4 Erfassen über die Schnittstelle (P2)

**Abnahme**

1. `POST /api/v1/journal-entries` mit drei Einkaufszeilen, einer Zuordnung zu einem Auftrag auf einer Zeile, einem Artikel mit `line` und `no_acquisition: true`: Die Buchung, die Zuordnung, die Anschaffung an der richtigen Zeile und «bestätigt allgemein» für die dritte Zeile entstehen in einem Schritt; «Wer trägt es?» zeigt alle drei Zeilen als entschieden.
2. `line` zeigt auf keine Einkaufszeile, der Nettobetrag des Artikels passt nicht zur Zeile, `line` steht in der Kurzform, oder eine Zeile hat einen Artikel und eine Zuordnung zu einer Person: 422, nichts wird gebucht.
4. Eine bestehende Anschaffung wird über die Schnittstelle an eine Zeile ihres Belegs gehängt: Rückgabefrist und Garantie bleiben, Steering und Kontrollzeile stimmen danach.
3. `GET /api/v1/acquisitions/unassigned` liefert offene Einkaufszeilen mit Zeilennummer und Text; `PUT …/suggestion` nimmt optional `line_id`.

## Technische Leitplanken

- Eine Migration: `acquisitions.transaction_line_id` (nullbar, Verweis auf die Zeile) und `transaction_line_id` für Vorschläge und den Vermerk «bestätigt allgemein». Bestehende Daten bleiben unberührt.
- `PurchaseCarrierService` arbeitet mit Einkaufszeilen statt Belegen; Liste, Übersicht, Kontrolle, Umbuchen und Rückgängig lesen nur von dort. Die Kontenebene aus `.218` bleibt.
- `GeneralCostsService` rechnet Anschaffungen mit Zeile auf diese Zeile; ohne Zeile wie bisher.
- Das Neuaufbauen von Zeilen beim Ändern einer Buchung (`LineAllocationService::inherit`) führt auch die Zeile einer Anschaffung nach.
- Kein Kunden-, Lieferanten- oder Personenname in Code, Tests oder Texten.
