# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/help_content.py
# Module Type: WinApp Contextual Help Content
# Purpose: Describe stable actions and offline help topics in the active language.
# Responsibilities:
#   - Supply searchable action descriptions, aliases and context metadata.
#   - Provide concise localized guides linked to stable action identifiers.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Localized offline descriptions for WinApp actions and help topics."""

from dataclasses import dataclass

from .help_search import HelpEntry, HelpKind
from .localization import current_language, gettext, gettext_noop


# Each tuple contains the source-English description, useful English search
# phrases, and relevant view contexts for one stable action identifier.
_ACTION_METADATA: dict[str, tuple[str, tuple[str, ...], tuple[str, ...]]] = {
    "app.exit": (gettext_noop("Close WinApp. An active Watcher can continue after restart."), ("quit", "close application", "exit program"), ()),
    "app.logs": (gettext_noop("Open the local application log folder."), ("logs", "log files", "troubleshooting"), ("settings", "watcher")),
    "edit.cut": (gettext_noop("Cut the selected text in the focused editor."), ("remove text", "delete selected text"), ()),
    "edit.copy": (gettext_noop("Copy selected text in the focused editor."), ("copy text", "clipboard"), ()),
    "edit.paste": (gettext_noop("Paste clipboard text into the focused editor."), ("paste text", "clipboard"), ()),
    "edit.select_all": (gettext_noop("Select all text in the focused editor."), ("select text", "mark everything"), ()),
    "photos.open": (gettext_noop("Open the Photos view and browse a gallery."), ("browse photos", "images", "albums", "pictures"), ("photos", "lightbox")),
    "photos.choose_gallery": (gettext_noop("Choose a gallery for Photos or explicitly select one for Watcher uploads."), ("change gallery", "upload destination", "album"), ("photos", "watcher")),
    "watch.open": (gettext_noop("Open the Watcher view to review capture and upload status."), ("automatic upload", "camera upload", "monitor uploads"), ("watcher",)),
    "watch.open_folder": (gettext_noop("Open the folder currently watched for new photographs."), ("photo folder", "source directory", "watched directory"), ("watcher",)),
    "watch.refresh": (gettext_noop("Reconcile the current or retained capture queue and recover safe processing."), ("retry queue", "refresh uploads", "pending photos", "recover uploads"), ("watcher", "activity")),
    "watch.settings": (gettext_noop("Open Watcher settings for its folder and upload behavior."), ("watch folder settings", "automatic upload settings"), ("watcher", "settings")),
    "watch.finish": (gettext_noop("Finish the active capture after recording its cutoff and settling accepted photographs."), ("stop capture", "end watcher", "finish uploads"), ("watcher", "flight")),
    "flight.saved": (
        gettext_noop("Browse saved flights and their locally retained PDF reports."),
        ("saved flights", "flight history", "reports", "existing pdf",
         "save flight document", "save flight report", "flight documents"),
        ("flight", "saved_flights"),
    ),
    "flight.create_pdf": (gettext_noop("Create a new local PDF revision from a saved stopped flight."), ("export flight pdf", "generate report", "render pdf", "new pdf", "save flight document", "save flight report", "flight document"), ("flight", "saved_flights")),
    "flight.open_pdf": (gettext_noop("Open the selected existing PDF with the system PDF viewer."), ("view report", "read saved pdf", "open existing pdf"), ("flight", "saved_flights")),
    "flight.finish": (gettext_noop("Finish the current flight and create its configured PDF editions."), ("end flight", "stop flight recording", "finish flight report"), ("flight",)),
    "import.open": (gettext_noop("Open the Import view to prepare a manual upload."), ("manual upload", "upload photos", "import images"), ("import",)),
    "import.files": (gettext_noop("Choose individual files for a manual import."), ("select photos", "upload files", "add images"), ("import",)),
    "import.folder": (gettext_noop("Choose a folder for a manual import."), ("upload directory", "import directory", "folder of photos"), ("import",)),
    "import.zip": (gettext_noop("Choose a ZIP archive to import its supported photographs."), ("archive upload", "extract photos", "compressed images"), ("import",)),
    "import.pause": (gettext_noop("Pause the active Import after its current safe work settles."), ("stop import temporarily", "hold upload"), ("import",)),
    "import.resume": (gettext_noop("Resume a paused Import using its saved destination and queue."), ("continue upload", "restart import", "unpause"), ("import",)),
    "activity.open": (gettext_noop("Open recent Activity and review local operation history."), ("history", "recent events", "upload results"), ("activity", "watcher", "import")),
    "ai.open": (gettext_noop("Open AI metadata tools and review available analysis work."), ("describe photos", "image recognition", "ai tags"), ("ai",)),
    "settings.open": (gettext_noop("Open application Settings."), ("preferences", "options", "configuration"), ("settings",)),
    "settings.backend": (gettext_noop("Choose the Qt or Tk desktop interface backend; a restart applies the change."), ("qt", "pyside", "tk", "interface backend"), ("settings",)),
    "settings.connections": (gettext_noop("Review saved website and gallery connections."), ("accounts", "connect website", "gallery access"), ("settings", "watcher", "import")),
    "settings.api_key": (gettext_noop("Open the local API-key connection controls."), ("api key", "persistent key", "credential"), ("settings",)),
    "help.search": (gettext_noop("Search commands and local help by task, label or menu location."), ("find command", "search help", "where is"), ()),
    "help.context": (gettext_noop("Open guidance for the current view."), ("context help", "what is this screen", "help for page"), ()),
    "help.shortcuts": (gettext_noop("Review available keyboard shortcuts."), ("hotkeys", "key combinations", "keyboard commands"), ()),
    "help.guide": (gettext_noop("Read the user guide for common WinApp workflows."), ("manual", "how to use", "instructions"), ()),
    "help.updates": (gettext_noop("Check for an available WinApp update."), ("upgrade", "new version", "update app"), ("settings",)),
    "help.diagnostics": (gettext_noop("Open support diagnostics and review local troubleshooting details."), ("support report", "diagnose problem", "debug"), ("settings", "watcher", "activity")),
    "help.about": (gettext_noop("Show WinApp version and project information."), ("version", "credits", "about dialog"), ()),
}


_LOCAL_ALIASES: dict[str, dict[str, tuple[str, ...]]] = {
    "cs": {
        "app.exit": ("ukončit", "zavřít aplikaci"), "app.logs": ("protokoly", "soubory logu"),
        "photos.open": ("fotky", "prohlížet fotografie", "snímky"), "photos.choose_gallery": ("vybrat galerii", "cíl nahrávání"),
        "watch.open": ("sledování", "automatické nahrávání"), "watch.open_folder": ("sledovaná složka", "adresář fotografií"),
        "watch.refresh": ("obnovit frontu", "čekající nahrávání", "obnovit nahrávání"), "watch.finish": ("ukončit sledování", "dokončit nahrávání"),
        "flight.saved": ("uložené lety", "historie letů", "existující PDF",
                         "uložená zpráva letu", "dokumenty letu", "uložit let"),
        "flight.create_pdf": ("vytvořit PDF", "nový PDF report", "vygenerovat zprávu",
                              "uložit let do PDF", "export letu", "vytvořit PDF zprávu"),
        "flight.open_pdf": ("otevřít uložené PDF", "zobrazit zprávu"), "flight.finish": ("ukončit let", "záznam letu"),
        "import.open": ("ruční nahrávání", "import fotografií"), "import.files": ("vybrat fotografie", "nahrát soubory"),
        "import.folder": ("nahrát složku", "adresář fotografií"), "import.zip": ("archiv ZIP", "rozbalit fotografie"),
        "import.pause": ("pozastavit import", "pozastavit nahrávání"),
        "import.resume": ("pokračovat v importu", "obnovit nahrávání"),
        "activity.open": ("historie", "události",), "ai.open": ("popis fotografií", "štítky AI"),
        "settings.open": ("nastavení", "předvolby"), "settings.connections": ("účty", "připojení galerie"),
        "help.search": ("hledat příkaz", "najít funkci"), "help.shortcuts": ("klávesové zkratky", "horké klávesy"),
        "help.guide": ("návod", "uživatelská příručka"), "help.diagnostics": ("diagnostika podpory", "řešení potíží"),
        "edit.cut": ("vyjmout text",), "edit.copy": ("kopírovat text",), "edit.paste": ("vložit text",), "edit.select_all": ("vybrat vše",),
        "watch.settings": ("nastavení sledování",), "settings.backend": ("backend rozhraní", "Qt", "Tk"),
        "settings.api_key": ("klíč API", "přihlašovací údaj"), "help.context": ("nápověda pro tuto obrazovku",),
        "help.updates": ("aktualizace aplikace", "nová verze"), "help.about": ("verze", "o aplikaci"),
    },
    "de": {
        "app.exit": ("beenden", "anwendung schließen"), "app.logs": ("protokolle", "logdateien"),
        "photos.open": ("fotos", "bilder ansehen", "bilder"), "photos.choose_gallery": ("galerie auswählen", "upload ziel"),
        "watch.open": ("überwachung", "automatischer upload"), "watch.open_folder": ("überwachter ordner", "fotoordner"),
        "watch.refresh": ("warteschlange aktualisieren", "ausstehende uploads", "uploads wiederholen"), "watch.finish": ("überwachung beenden", "uploads abschließen"),
        "flight.saved": ("gespeicherte flüge", "flugverlauf", "vorhandenes pdf",
                         "gespeicherter flugbericht", "flugunterlagen"),
        "flight.create_pdf": ("pdf erstellen", "neuer flugbericht", "bericht erzeugen",
                              "flug als pdf speichern", "flug exportieren", "pdf bericht erstellen"),
        "flight.open_pdf": ("gespeichertes pdf öffnen", "bericht ansehen"), "flight.finish": ("flug beenden", "flugaufzeichnung"),
        "import.open": ("manueller upload", "fotos importieren"), "import.files": ("fotos auswählen", "dateien hochladen"),
        "import.folder": ("ordner hochladen", "fotoordner"), "import.zip": ("zip archiv", "fotos entpacken"),
        "import.pause": ("import pausieren",), "import.resume": ("import fortsetzen",),
        "activity.open": ("verlauf", "ereignisse"), "ai.open": ("fotos beschreiben", "ki tags"),
        "settings.open": ("einstellungen", "optionen"), "settings.connections": ("konten", "galerieverbindungen"),
        "help.search": ("befehl suchen", "funktion finden"), "help.shortcuts": ("tastenkürzel", "hotkeys"),
        "help.guide": ("handbuch", "benutzerhandbuch"), "help.diagnostics": ("support diagnose", "fehlerbehebung"),
        "edit.cut": ("text ausschneiden",), "edit.copy": ("text kopieren",), "edit.paste": ("text einfügen",), "edit.select_all": ("alles auswählen",),
        "watch.settings": ("watcher einstellungen",), "settings.backend": ("oberflächen backend", "Qt", "Tk"),
        "settings.api_key": ("api schlüssel", "zugangsdaten"), "help.context": ("hilfe für diese ansicht",),
        "help.updates": ("app aktualisieren", "neue version"), "help.about": ("version", "über die app"),
    },
    "sv": {
        "app.exit": ("avsluta", "stäng programmet"), "app.logs": ("loggar", "loggfiler"),
        "photos.open": ("foton", "bläddra bland bilder", "bilder"), "photos.choose_gallery": ("välj galleri", "uppladdningsmål"),
        "watch.open": ("bevakning", "automatisk uppladdning"), "watch.open_folder": ("bevakad mapp", "fotomapp"),
        "watch.refresh": ("uppdatera kön", "väntande uppladdningar", "försök igen"), "watch.finish": ("avsluta bevakning", "slutför uppladdningar"),
        "flight.saved": ("sparade flygningar", "flyghistorik", "befintlig pdf",
                         "sparad flygrapport", "flygdokument"),
        "flight.create_pdf": ("skapa pdf", "ny flygrapport", "generera rapport",
                              "spara flygning som pdf", "exportera flygning", "skapa pdf-rapport"),
        "flight.open_pdf": ("öppna sparad pdf", "visa rapport"), "flight.finish": ("avsluta flygning", "flyginspelning"),
        "import.open": ("manuell uppladdning", "importera foton"), "import.files": ("välj foton", "ladda upp filer"),
        "import.folder": ("ladda upp mapp", "fotomapp"), "import.zip": ("zip-arkiv", "packa upp foton"),
        "import.pause": ("pausa import",), "import.resume": ("återuppta import",),
        "activity.open": ("historik", "händelser"), "ai.open": ("beskriv foton", "ai-taggar"),
        "settings.open": ("inställningar", "alternativ"), "settings.connections": ("konton", "gallerikopplingar"),
        "help.search": ("sök kommando", "hitta funktion"), "help.shortcuts": ("kortkommandon", "snabbtangenter"),
        "help.guide": ("handbok", "användarguide"), "help.diagnostics": ("supportdiagnostik", "felsökning"),
        "edit.cut": ("klipp ut text",), "edit.copy": ("kopiera text",), "edit.paste": ("klistra in text",), "edit.select_all": ("markera allt",),
        "watch.settings": ("watcher inställningar",), "settings.backend": ("gränssnittets backend", "Qt", "Tk"),
        "settings.api_key": ("api-nyckel", "inloggningsuppgifter"), "help.context": ("hjälp för den här vyn",),
        "help.updates": ("uppdatera appen", "ny version"), "help.about": ("version", "om appen"),
    },
}

_LOCAL_TOPIC_ALIASES: dict[str, dict[str, tuple[str, ...]]] = {
    "cs": {
        "help.overview": ("začínáme", "základní postup", "jak používat"),
        "help.keyboard": ("klávesové zkratky", "klávesové příkazy"),
        "help.photos": ("prohlížet fotografie", "alba"),
        "help.lightbox": ("zvětšená fotografie", "prohlížeč fotografií"),
        "help.watcher": ("automatické nahrávání", "fronta", "nahrávání"),
        "help.import": ("ruční nahrávání", "nahrát fotografie", "archiv"),
        "help.activity": ("historie", "události", "výsledky"),
        "help.flight": ("zpráva o letu", "historie letů", "PDF zpráva"),
        "help.ai": ("popis fotografií", "štítky obrázků", "metadata AI"),
        "help.settings": ("předvolby", "možnosti", "nastavení"),
        "help.support": ("řešení potíží", "zpráva podpory", "diagnostika"),
        "help.recovery": ("obnovit nahrávání", "přerušené nahrávání", "čekající fronta"),
        "help.sim_time": ("synchronizace času simbrief", "synchronizace UTC", "čas simulátoru"),
    },
    "de": {
        "help.overview": ("erste schritte", "grundlegender ablauf", "bedienung"),
        "help.keyboard": ("tastenkürzel", "tastenbefehle"),
        "help.photos": ("bilder ansehen", "alben"),
        "help.lightbox": ("großes foto", "fotoansicht"),
        "help.watcher": ("automatische uploads", "warteschlange", "kamera uploads"),
        "help.import": ("manueller upload", "fotos hochladen", "archiv"),
        "help.activity": ("verlauf", "ereignisse", "ergebnisse"),
        "help.flight": ("flugbericht", "flugverlauf", "pdf bericht"),
        "help.ai": ("fotos beschreiben", "bildmarkierungen", "ki metadaten"),
        "help.settings": ("einstellungen", "optionen", "konfiguration"),
        "help.support": ("fehlerbehebung", "supportbericht", "diagnose"),
        "help.recovery": ("uploads wiederherstellen", "unterbrochener upload", "warteschlange fortsetzen"),
        "help.sim_time": ("uhrzeit synchronisieren", "utc synchronisierung", "simulatorzeit"),
    },
    "sv": {
        "help.overview": ("kom igång", "grundläggande arbetsflöde", "användning"),
        "help.keyboard": ("kortkommandon", "tangentkommandon"),
        "help.photos": ("bläddra bland bilder", "album"),
        "help.lightbox": ("stor bild", "bildvisare"),
        "help.watcher": ("automatiska uppladdningar", "kö", "kamera uppladdning"),
        "help.import": ("manuell uppladdning", "ladda upp foton", "arkiv"),
        "help.activity": ("historik", "händelser", "resultat"),
        "help.flight": ("flygrapport", "flyghistorik", "pdf-rapport"),
        "help.ai": ("beskriv foton", "bildtaggar", "ai-metadata"),
        "help.settings": ("inställningar", "alternativ", "konfiguration"),
        "help.support": ("felsökning", "support rapport", "diagnostik"),
        "help.recovery": ("återställ uppladdningar", "avbruten uppladdning", "återuppta kön"),
        "help.sim_time": ("synkronisera tid", "utc-synkronisering", "simulatortid"),
    },
}


def action_entry(
    action_id: str,
    label: str,
    path: tuple[str, ...] = (),
    shortcut: str = "",
    unavailable: str = "",
    kind: HelpKind = "menu",
) -> HelpEntry:
    """Build searchable localized metadata for a menu action.

    Args:
        action_id (str): Stable identifier registered by a UI adapter.
        label (str): Current localized label supplied by that adapter.
        path (tuple[str, ...]): Current localized menu path, if available.
        shortcut (str): Current shortcut supplied by the adapter.
        unavailable (str): Current explanation when the action is unavailable.
        kind (HelpKind): Entry category, defaulting to a menu command.

    Returns:
        HelpEntry: Search entry with adapter-owned live labels and stable
            descriptive metadata; unknown identifiers receive empty metadata.
    """
    description, aliases, contexts = _ACTION_METADATA.get(
        action_id, ("", (), ()),
    )
    local_aliases = _LOCAL_ALIASES.get(
        current_language(), {},
    ).get(action_id, ())
    return HelpEntry(
        entry_id=action_id,
        kind=kind,
        label=label,
        path=path,
        shortcut=shortcut,
        description=gettext(description) if description else "",
        aliases=aliases + local_aliases,
        contexts=contexts,
        unavailable=unavailable,
    )


@dataclass(frozen=True)
class HelpTopic:
    """A compact offline help article linked to relevant app commands.

    Attributes:
        topic_id (str): Stable topic identifier.
        title (str): Localized article heading.
        body (str): Localized plain text steps.
        action_ids (tuple[str, ...]): Related stable command identifiers.
        contexts (tuple[str, ...]): Views where the article is relevant.
        aliases (tuple[str, ...]): Search phrases in English and local language.
    """

    topic_id: str
    title: str
    body: str
    action_ids: tuple[str, ...]
    contexts: tuple[str, ...]
    aliases: tuple[str, ...]

    def entry(self) -> HelpEntry:
        """Convert this article to a searchable help entry.

        Returns:
            HelpEntry: Localized article entry with its stable links and context.
        """
        return HelpEntry(
            entry_id=self.topic_id,
            kind="topic",
            label=self.title,
            description=self.body,
            aliases=self.aliases,
            contexts=self.contexts,
        )


def help_topics() -> tuple[HelpTopic, ...]:
    """Return the active-language offline topics in stable display order.

    Returns:
        tuple[HelpTopic, ...]: Localized guides for common WinApp workflows.
    """
    definitions = (
        ("help.overview", gettext_noop("User guide"), gettext_noop("1. Open Photos to browse, or Import to upload files, a folder or a ZIP.\n2. Use Watcher for ongoing capture and review Activity for recent results.\n3. Open Settings for connections and preferences.\n4. Help search works offline; select a result to see its current menu location."), ("photos.open", "import.open", "watch.open", "activity.open", "settings.open", "help.search"), (), ("getting started", "basic workflow", "how to use")),
        ("help.keyboard", gettext_noop("Keyboard shortcuts"), gettext_noop("Ctrl+O opens file import. Ctrl+, opens Settings. Ctrl+Shift+P opens command and help search. F1 opens contextual help. Ctrl+Shift+D opens support diagnostics. Use standard Ctrl+C, Ctrl+X, Ctrl+V and Ctrl+A in text fields. On macOS, use Command in place of Ctrl where the application provides the platform equivalent, including Command+Shift+P for search."), ("import.files", "settings.open", "help.search", "help.context", "help.diagnostics", "edit.copy", "edit.cut", "edit.paste", "edit.select_all"), (), ("hotkeys", "keyboard commands")),
        ("help.photos", gettext_noop("Photos"), gettext_noop("1. Open a gallery and browse its albums.\n2. Select a photograph to inspect it; open the Lightbox for a larger view and photo actions.\n3. Choosing a gallery for Photos does not silently change the Watcher destination. Use the explicit Watcher choice when you intend to change uploads."), ("photos.open", "photos.choose_gallery"), ("photos", "lightbox"), ("browse images", "albums")),
        ("help.lightbox", gettext_noop("Lightbox"), gettext_noop("Open a photo from Photos to view it larger. Use the available photo controls to inspect or prepare that selected image. Escape returns to the gallery. The Lightbox does not change the Watcher queue or upload destination."), ("photos.open", "photos.choose_gallery"), ("lightbox", "photos"), ("large photo", "photo viewer")),
        ("help.watcher", gettext_noop("Uploads"), gettext_noop("1. Choose the Watcher destination and watched folder.\n2. Start Watcher to capture new files; files already present at startup are excluded.\n3. Review the queue and Activity. Refresh queue reconciles safe work without clearing retry waits.\n4. Finish records a cutoff and settles accepted files. An interrupted capture can be reviewed after restart."), ("watch.open", "watch.open_folder", "photos.choose_gallery", "watch.refresh", "watch.finish", "activity.open"), ("watcher", "photos"), ("automatic uploads", "camera uploads", "queue")),
        ("help.import", gettext_noop("Import"), gettext_noop("1. Choose files, a folder or a ZIP archive.\n2. Review the prepared items and destination before starting.\n3. Pause when needed; Resume continues the saved queue and destination.\n4. Imported sources are retained locally for verification."), ("import.open", "import.files", "import.folder", "import.zip", "import.pause", "import.resume"), ("import",), ("manual upload", "upload photos", "archive")),
        ("help.activity", gettext_noop("Activity"), gettext_noop("Open Activity to review recent local operation results. Use the full history when you need older entries. Activity helps explain what happened; it does not retry or change an upload by itself."), ("activity.open", "help.diagnostics"), ("activity",), ("history", "events")),
        ("help.flight", gettext_noop("Flight"), gettext_noop("Finish flight records the ending state and can create configured report editions. To render a new PDF later, select a stopped saved flight and create a local PDF revision. To read a PDF that already exists, open that saved file; this does not create a new report."), ("flight.finish", "flight.saved", "flight.create_pdf", "flight.open_pdf"), ("flight", "saved_flights"), ("flight report", "flight history", "pdf report")),
        ("help.ai", gettext_noop("AI metadata"), gettext_noop("Open AI to review metadata analysis work. AI availability depends on the configured connection and current server access. Reviewing this view does not start a new upload."), ("ai.open", "settings.connections", "settings.api_key"), ("ai", "settings"), ("describe photos", "image tags")),
        ("help.settings", gettext_noop("Settings"), gettext_noop("Open Settings to review the interface, backend and saved connections. WinApp uses its built-in dark appearance; it does not offer a light/dark toggle. A backend change takes effect after restart. Connection changes can affect which gallery is available to uploads; verify the destination before starting work."), ("settings.open", "settings.backend", "settings.connections", "settings.api_key"), ("settings",), ("preferences", "options")),
        ("help.support", gettext_noop("Support diagnostics"), gettext_noop("Open Support diagnostics to inspect local status and troubleshooting details. Logs remain on this computer. Review the report before sharing it because it can contain operational information."), ("help.diagnostics", "app.logs"), ("settings", "activity", "watcher"), ("troubleshooting", "support report")),
        ("help.recovery", gettext_noop("Recover interrupted uploads"), gettext_noop("1. Open Watcher and use Refresh upload queue to reconcile eligible retained work.\n2. After an interrupted capture, review the saved session and its first pending file before continuing.\n3. For a paused manual import, open Import and choose Resume; it uses the saved destination and queue.\n4. If the destination or retained evidence cannot be verified, use Support diagnostics and follow the displayed review guidance."), ("watch.open", "watch.refresh", "import.open", "import.resume", "help.diagnostics"), ("watcher", "import", "activity"), ("interrupted upload", "restart uploads", "recover queue", "pending photos")),
        ("help.sim_time", gettext_noop("Sync UTC time while watching"), gettext_noop("Sync UTC time is an opt-in Watcher preference and is off by default. Turn it on in Watcher settings, then start watching. UTC synchronization runs while Watcher is active independently of flight recording; enabling it does not start recording. Turning it off stops UTC correction while photo watching can continue. The choice is remembered."), ("watch.open", "watch.settings", "settings.open", "import.open"), ("watcher", "settings", "import"), ("sync utc", "simulator time", "flight simulator clock", "real-world utc")),
    )
    topics: list[HelpTopic] = []
    for topic_id, title, body, action_ids, contexts, aliases in definitions:
        topics.append(HelpTopic(
            topic_id=topic_id,
            title=gettext(title),
            body=gettext(body),
            action_ids=action_ids,
            contexts=contexts,
            aliases=aliases + _LOCAL_TOPIC_ALIASES.get(
                current_language(), {},
            ).get(topic_id, ()),
        ))
    return tuple(topics)
