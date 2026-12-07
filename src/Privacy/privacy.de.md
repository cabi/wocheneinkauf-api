# Datenschutzhinweise

Diese Hinweise erklären nach Art. 13 DSGVO, welche personenbezogenen Daten
der Wocheneinkauf-Dienst auf {{API_URL}} verarbeitet, wozu, und welche
Rechte du hast. Sie beschreiben den ungünstigsten Fall: alles, was der
Dienst überhaupt verarbeiten kann. Der Dienst hat keine Benutzerkonten.

## Verantwortlich

Verantwortlich ist:

- **{{OPERATOR}}**
- Kontakt: {{CONTACT}}

## Wozu der Dienst da ist

Wocheneinkauf ist eine gemeinsame Einkaufsliste. Der Server speichert eine
Liste und gleicht sie zwischen den Geräten aller ab, die den Code der Liste
kennen. Das ist der einzige Zweck der Verarbeitung.

## Welche Daten verarbeitet werden

- **Inhalt der Liste:** der Name der Liste, die Texte der Einträge, die
  Namen, die Nutzer als Verfasser eines Eintrags eintragen, ob ein Eintrag
  abgehakt ist, und wann er hinzugefügt wurde. Was du in diese Felder
  schreibst, entscheidest du – bitte trage keine sensiblen Informationen
  ein.
- **Fotos**, die Nutzer an Einträge hängen (je höchstens {{MAX_PHOTO_MB}} MB),
  und ein verkleinertes Vorschaubild davon. Die Android-App und der Webclient kodieren jedes
  Foto vor dem Hochladen neu und entfernt dabei Metadaten wie Aufnahmeort,
  Kameramodell und Aufnahmezeit; das Kommandozeilenprogramm entfernt sie
  ebenfalls und behält nur die Ausrichtung des Bildes. Fotos, die andere
  Programme hochladen, speichert der Server genau so, wie sie gesendet
  wurden.
- **Gemerkte Fotos:** Ein Foto kann mit einer Bezeichnung für die Liste
  gemerkt werden, damit es beim nächsten Einkauf wieder vorgeschlagen wird.
  Höchstzahl gemerkter Fotos pro Liste: {{MAX_PERSISTENT_PHOTOS}}.
- **Der Code der Liste:** Der Server speichert nur einen Hash davon, nicht
  den Code selbst. Einen verlorenen Code kann er weder anzeigen noch
  wiederherstellen.
- **Zeitpunkt des letzten Zugriffs** auf eine Liste, für die unten
  beschriebene automatische Löschung.
- **Deine IP-Adresse:** Jede Verbindung überträgt sie. Die Serversoftware
  nutzt sie nur im Arbeitsspeicher (RAM), um die Zahl der Anfragen pro
  Adresse zu begrenzen (Schutz vor Missbrauch). Sie wird nicht auf die
  Festplatte geschrieben und von der Serversoftware nicht protokolliert;
  spätestens nach einem Tag oder beim Neustart des Servers ist sie weg. Ein
  vorgeschalteter Reverse Proxy oder der Hoster kann Verbindungen
  protokollieren (meist IP-Adresse, Zeitpunkt und aufgerufene Adresse), für
  Betrieb und Sicherheit. Tut der Betreiber das, informiert er dich darüber
  und darüber, wie lange diese Protokolle aufbewahrt werden.

Die Webseite, die ein geteilter Link öffnet, gehört zu diesem Dienst. Der
Code steht in einem solchen Link hinter dem `#` und wird beim Laden der
Seite nicht an den Server gesendet. Bei Listenanfragen überträgt der
Webclient ihn im Header `X-Wocheneinkauf-List`.

Der Webclient speichert deinen gewählten Namen, Listencodes und Listennamen,
die zuletzt ausgewählte Liste, Sprache, zuletzt verwendete Emojis und den
Stand gelesener Datenschutzhinweise im lokalen Browserspeicher. Diese Daten
bleiben bis zum Verlassen der Liste oder Löschen der Website-Daten auf deinem
Gerät; das Löschen von Website-Daten löscht keine Liste auf dem Server.
Öffentliche Programmdateien und Wortvorschläge können lokal zwischengespeichert
werden. Listeninhalte und Fotos werden nicht im PWA-Cache gespeichert.

## Rechtsgrundlage

- Art. 6 Abs. 1 lit. b DSGVO: Bereitstellung des Dienstes, den du nutzt –
  Speichern und Abgleichen deiner Liste.
- Art. 6 Abs. 1 lit. f DSGVO: berechtigtes Interesse, den Dienst vor
  Missbrauch und Überlastung zu schützen (Begrenzung der Anfragen anhand der
  IP-Adresse).

Du bist weder gesetzlich noch vertraglich verpflichtet, Daten anzugeben.
Ohne Inhalte funktioniert der Dienst nicht; ohne IP-Adresse ist keine
Verbindung möglich.

## Was der Dienst nicht tut

- Keine Benutzerkonten, kein Tracking, keine Analyse, keine Werbung, keine
  Cookies.
- Keine automatisierten Entscheidungen und kein Profiling.
- Keine Weitergabe an Dritte. Einzige Ausnahme ist der Hoster, der den
  Server im Auftrag des Betreibers betreibt (als Auftragsverarbeiter). Die
  Serversoftware selbst übermittelt keine Daten in Länder außerhalb der EU;
  wo der Server steht, hängt vom Hosting des Betreibers ab.

## Sicherheit – bitte lesen

- Die Daten werden bei der Übertragung verschlüsselt (TLS/HTTPS), auf dem
  Server aber **unverschlüsselt** gespeichert. Es gibt **keine
  Ende-zu-Ende-Verschlüsselung**: Betreiber und Hoster können Inhalte und
  Fotos technisch lesen.
- **Wer den Link oder den Code einer Liste hat, kann sie lesen und
  ändern.** Teile ihn nur mit Menschen, die Zugriff haben sollen.

## Speicherdauer und Löschung

- Einen Eintrag löschen (oder die abgehakten Einträge entfernen) entfernt
  ihn sofort vom Server. Sein Foto bleibt, solange es gemerkt ist oder ein
  anderer Eintrag es nutzt.
- Beim Verschieben bleiben die vorherigen Eintragsdaten für Rückgängig
  bis zu einer Stunde plus die Zeit bis zum nächsten Aufräumlauf gespeichert.
  Dafür benötigte ursprüngliche Fotos bleiben für diese Stunde geschützt;
  anschließend beginnt ihre normale Löschfrist.
- Wer mehrere Listen auf einmal teilt, erzeugt einen Bündel-Link. Der
  Server speichert die Codes dieser Listen verschlüsselt; entschlüsseln
  lassen sie sich nur mit dem Link. Das Bündel wird nach {{BUNDLE_DAYS}} Tagen
  plus der Zeit bis zum nächsten Aufräumlauf gelöscht; die Listen selbst
  bleiben davon unberührt.
- Gemerkte Fotos bleiben, bis jemand sie aus den gemerkten Fotos entfernt
  oder die Liste gelöscht wird.
- Ein Foto, das weder gemerkt ist noch von einem Eintrag genutzt wird,
  bleibt noch bis zu {{PHOTO_GRACE_MINUTES}} Minuten plus die Zeit bis zum
  nächsten Aufräumlauf des Servers gespeichert (damit sich das Löschen
  rückgängig machen lässt) und wird dann samt Vorschaubild gelöscht.
- Eine Liste in der App verlassen oder löschen lässt die App die Liste auf
  deinem Gerät nur **vergessen**. Für alle anderen, die den Code haben,
  bleibt sie auf dem Server.
- Der Server löscht eine Liste mit allem Inhalt samt Fotos automatisch: eine
  Liste ohne Einträge nach {{EMPTY_DAYS}} Tagen ohne jeden Zugriff, eine
  Liste mit Einträgen nach {{IDLE_DAYS}} Tagen ohne jeden Zugriff. Jede
  Nutzung der Liste durch irgendein Mitglied zählt als Zugriff.

## Deine Rechte

Du hast das Recht auf Auskunft (Art. 15 DSGVO), Berichtigung (Art. 16),
Löschung (Art. 17), Einschränkung der Verarbeitung (Art. 18),
Datenübertragbarkeit (Art. 20) und auf Widerspruch gegen eine Verarbeitung
aufgrund berechtigten Interesses (Art. 21). Vieles davon kannst du in der App
selbst erledigen: Jedes Mitglied kann Einträge bearbeiten und löschen. Für
alles andere wende dich an den Betreiber (siehe oben). Weil es keine Konten
gibt, kann der Betreiber eine Liste nur finden, wenn du ihm ihren Code
nennst.

Außerdem hast du das Recht auf Beschwerde bei einer
Datenschutz-Aufsichtsbehörde (Art. 77 DSGVO), insbesondere in dem
EU-Mitgliedstaat, in dem du lebst oder arbeitest.
