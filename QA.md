# Atlas WebP Converter · ověření pracovní verze 2.0.0 nad 416aa1b

Převod používá oprávnění WordPressu k nahrávání. Hromadnou rekompresi spouští správce. Zahrnuje obrázky i jejich metadata, případně EXIF s informacemi o zařízení a poloze. Testy používají umělé obrázky.

- Převod nového souboru dodržuje volbu mazání originálů. Při vypnutém mazání se původní soubor ukládá s označením _original. Ověřena shoda obsahu, kolize názvů, rozměry, průhlednost, GD, Imagick, HEIC, ICC a varianty médií WordPressu.
- Hromadná komprese JPEG přepisuje soubory na místě. Předem zálohuj celý adresář uploads. Volba zachování originálů pro nový upload se na dávku nevztahuje. Při obnově zastav dávku, vyčkej na dokončení běžících zápisů, vrať dotčené soubory ze zálohy na původní cesty a ověř jejich obsah a náhledy.
- Zastavení dokončí aktuální dávku. Pokračování používá stejnou otevřenou stránku, účet, seznam a parametry. Platnost seznamu je nejvýše hodina od načtení. Po zavření stránky či vypršení relace není možné navázání zaručit. Nové spuštění znovu prochází soubory a může způsobit další ztrátovou kompresi.
- Prošlo zpracování 45 JPEGů po 20, 20 a 5, kontrola dosud nezměněných souborů i obnova přesných původních dat. V prohlížeči se tlačítka ověřují se simulovanou odpovědí. Obnovu plné knihovny po výpadku serveru má ještě ověřit správce cílového webu.
