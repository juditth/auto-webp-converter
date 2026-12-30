# Atlas WebP Converter · ověření pracovní verze 2.1.0

Převod používá oprávnění WordPressu k nahrávání. Hromadnou rekompresi spouští správce. Zahrnuje obrázky i jejich metadata, případně EXIF s informacemi o zařízení a poloze. Testy používají umělé obrázky.

- Převod nového souboru dodržuje volbu mazání originálů. Při vypnutém mazání se původní soubor ukládá s označením _original. Ověřena shoda obsahu, kolize názvů, rozměry, průhlednost, GD, Imagick, HEIC, ICC a varianty médií WordPressu.
- Hromadná komprese JPEG přepisuje soubory na místě. Předem zálohuj celý adresář uploads. Volba zachování originálů pro nový upload se na dávku nevztahuje. Při obnově zastav dávku, vyčkej na dokončení běžících zápisů, vrať dotčené soubory ze zálohy na původní cesty a ověř jejich obsah a náhledy.
- Zastavení dokončí aktuální dávku. Pokračování používá stejnou otevřenou stránku, účet, seznam a parametry. Platnost seznamu je nejvýše hodina od načtení. Po zavření stránky či vypršení relace není možné navázání zaručit. Nové spuštění znovu prochází soubory a může způsobit další ztrátovou kompresi.
- Prošlo zpracování 45 JPEGů po 20, 20 a 5, kontrola dosud nezměněných souborů i obnova přesných původních dat. V prohlížeči se tlačítka ověřují se simulovanou odpovědí. Obnovu plné knihovny po výpadku serveru má ještě ověřit správce cílového webu.

## Integrační testy administrace

V místním projektu spusťte `ATLAS_ADMIN_ONLY=1 ./atlas frontend`. Sada `tests/integration/actions.php` běží na dočasném webu. Ověřuje dávkové zpracování s GD, s ImageMagickem i stav bez obou knihoven. Kontroluje neplatné a přeskočené soubory, limity, vypršení relace, zachování neznámých barevných profilů a vytvoření ochranných souborů u logů. Pro měření včetně veřejného webu použijte `./atlas coverage`.
