# Mehr als 62 Sprachen für Inhalte

English: [More than 62 content languages](../content-languages.md)

Eine Sprache für Inhalte hat einen von 62 Plätzen in den Sprachmasken der Datenbank. Auf einer Datenbank, die mit
Exponential geteilt wird, kann eine Website mehr Sprachen haben. Eingeschaltet werden sie in Exponential.

## Was die Plattform damit macht

Sie liest und speichert Inhalte, Namen, URL-Aliase, Inhaltstypen, Objektzustände und die Liste der Sprachen in allen
Sprachen. Die Nummern der Sprachen ohne Platz beginnen bei 1000000001. Die Plattform und Exponential speichern sie gleich.

Versionen bis 7.5.45 speichern auf einer solchen Website nichts. Das steht dann in der Meldung, und nichts wird geändert.

## Einschalten

1. Bringen Sie jede Plattform auf dieser Datenbank auf eine Version nach 7.5.45. Wo das TagsBundle verwendet wird, braucht
   auch dieses eine Version, die in diesen Sprachen speichern kann; der Befehl in Schritt 2 sagt, wenn die installierte
   das nicht kann. Eine zweite Plattform auf der Datenbank kann Exponential nicht
   erkennen.
2. Führen Sie `php bin/console exponential:languages:prepare` aus. Der Befehl legt die Tabellen für diese Sprachen an, wo
   sie fehlen, und hält für Exponential in der Datenbank fest, dass die Plattform in diesen Sprachen speichern kann. Er
   ändert keine Inhalte, und ein zweiter Aufruf ändert nichts. Eine neue Installation mit `ezplatform:install` hat
   beides schon.
3. Schalten Sie die Sprachen in Exponential mit `./console exp:language:extra enable` ein. Der Befehl sagt, was fehlt und
   wann Sie ihn ein zweites Mal ausführen.

## Das Recht, ezsite_data zu lesen

Die Plattform liest in der Tabelle `ezsite_data`, ob die Website mehr als 62 Sprachen hat. Kann sie das nicht lesen,
speichert sie nichts: Ohne dieses Wissen könnten Übersetzungen verloren gehen.

- **Die Datenbank fällt kurz aus:** Die Meldung sagt, dass das meist vorübergeht. Die Antwort bleibt fünf Minuten im
  Cache und wird in dieser Zeit verwendet.
- **Der Datenbankbenutzer darf die Tabelle nicht lesen:** Die Meldung nennt die Tabelle. Geben Sie dem Benutzer das Recht,
  sie zu lesen. Der Benutzer einer gewöhnlichen Installation hat dieses Recht.
- **Es gibt die Tabelle nicht:** Die Website hat höchstens 62 Sprachen, und alles funktioniert.

## Grenzen der Sprachen ohne Platz

Diese Grenzen gelten auch in Exponential.

- **Hauptsprache:** Inhalte, Inhaltstypen, Objektzustände und ihre Gruppen brauchen eine Hauptsprache mit einem Platz.
  Die anderen Sprachen sind Übersetzungen.
- **Optionen eines Auswahlfelds:** Eine Sprache ohne Platz verwendet die Optionen der Hauptsprache. Eigene Optionen
  werden abgelehnt, bevor etwas gespeichert wird, und die Meldung nennt das Feld und die Sprache. Verwenden Sie dort die
  Optionen der Hauptsprache, oder geben Sie der Sprache einen der 62 Plätze. Namen und Beschreibungen von Feldern lassen
  sich in jede Sprache übersetzen.
- **URL-Aliase:** Eine Location hat eine Adresse in einer Sprache ohne Platz nur neben einer in einer Sprache mit
  Platz. Ein eigener URL-Alias in einer solchen Sprache kann zu einem Ziel mit bis zu 255 Byte führen. Ein längeres wird abgelehnt,
  bevor etwas gespeichert wird.
