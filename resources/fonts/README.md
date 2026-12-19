# Bundled font

This directory contains the Japanese font bundled with Mangatica Art Studio for
speech-bubble lettering.

- File: `NotoSansJP-Regular.ttf`
- Font: Noto Sans JP Regular (static TrueType instance, weight 400)
- Source: Noto Sans JP variable font from Google Fonts
  (<https://github.com/google/fonts/tree/main/ofl/notosansjp>, `NotoSansJP[wght].ttf`)
- License: SIL Open Font License, Version 1.1 (see `OFL.txt`).
  Copyright 2014-2021 Adobe (<http://www.adobe.com/>), with Reserved Font Name 'Source'.
- Modification: the variable font was instanced at weight 400 (Regular) with
  fontTools (`varLib.instancer`) so that GD / FreeType renders a regular weight.
  The font was otherwise not modified and the name is unchanged.

Keep `OFL.txt` together with `NotoSansJP-Regular.ttf` when redistributing.
