# Archiv-Einstellungen

Zugriff über Sulu Admin → Archiv → Einstellungen (falls implementiert)

![Settings](img/settings.de.png)

## Konfiguration

Die Hauptkonfiguration erfolgt in `config/packages/sulu_archive.yaml`:

```yaml
sulu_archive:
    default_type: 'default'
    types:
        default:
            name: 'sulu_archive.types.default'
            color: '#6c757d'
        # ... weitere Typen
```

Die URL eines Archivs kommt aus der Eigenschaft `url` der Archiv-Vorlage (Formular-XML). Die frühere
Option `sulu_archive.routing.route_schema` hatte nie eine Wirkung; sie ist seit 1.5.7 veraltet und kann
aus der Konfiguration entfernt werden.

## Archiv-Eintrag Optionen

Jeder Archiv-Eintrag unterstützt folgende Optionen:

### Grundeinstellungen
- **Typ** - Auswahl aus konfigurierten Archiv-Typen
- **Autor anzeigen** - Autorname im Frontend anzeigen (Reiter „Einstellungen“, Abschnitt „Anzeige auf der Website“)
- **Datum anzeigen** - Veröffentlichungsdatum im Frontend anzeigen (Reiter „Einstellungen“, Abschnitt „Anzeige auf der Website“)

### Inhaltsfelder
- **Titel** - Haupttitel (erforderlich)
- **Untertitel** - Optionaler sekundärer Titel
- **Zusammenfassung** - Kurze Einleitung
- **Text** - Hauptinhalt mit Rich-Text-Editor
- **Fußzeile** - Fußnoten, Quellenangaben

### Medien
- **Hauptbild** - Hero-/Featured-Bild
- **Dokument** - PDF oder andere herunterladbare Datei
- **Galerie** - Mehrere Bilder (über Template-Blöcke)

### Autoreninformationen
- **Autor** - Sulu-Kontakt als Autor
- **Verfassungsdatum** - Veröffentlichungsdatum

## Template-Konfiguration

Templates sind gespeichert in `Resources/config/templates/archives/`:

```xml
<template xmlns="http://schemas.sulu.io/template/template"
          xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
          xsi:schemaLocation="http://schemas.sulu.io/template/template http://schemas.sulu.io/template/template.xsd">
    <key>archive</key>
    <view>archive</view>
    <controller>Manuxi\SuluArchiveBundle\Controller\Website\ArchiveController::indexAction</controller>
    <!-- Eigenschaften -->
</template>
```
