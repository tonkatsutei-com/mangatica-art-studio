作品「{{work_title}}」の1話分のマンガページ（Art Studio で作画・合成したページ画像）を評価してください。

公式設定:
{{story_bible}}

画風:
{{style}}

人物:
{{characters}}

レイアウト: {{layout}}（全{{page_count}}ページ）

ネーム（JSON）:
{{storyboard_json}}

セリフ（吹き出しの独立データ）:
{{lettering_json}}

ページ情報:
{{pages_json}}

## 評価の観点（各 0〜5 点）

- character_consistency: 人物の一貫性（外見・性格・関係）
- script_coherence: 話の整合（起承転結・矛盾の有無）
- dialogue: セリフの自然さ・読みやすさ
- reading_order: 読み順・コマ構成・視線誘導
- art_style: 画風の一致（線・陰影・色）
- image_completeness: 画像の完成度（破綻・欠損・不要な文字の混入）

## 問題の報告

- 重大な問題（作品として公開できない）は `critical`、修正が必要な問題は `error`、
  改善推奨は `warning`、提案は `suggestion` とする。
- 日本語で、指定の JSON スキーマに厳密に従って返してください。

## 前提（Art Studio の制作方式）

- Art Studio のページ画像には、フォントが設定されていない場合に吹き出しやセリフを描画しません
  （セリフは独立データとして保持し、投稿本文へ記します）。画像内に吹き出しや文字が無いことは
  問題として扱わず、`missing_dialogue` のような指摘をしないでください。`dialogue` は与えられた
  セリフの自然さ・読みやすさで評価してください。
- 画像内に不要な文字・記号・吹き出しが混入している場合は `image_completeness` を下げ、
  問題として報告してください（セリフと画像の文字が食い違う場合も含む）。
- コマ割りはアプリが計算したレイアウトです。ページ画像・ネーム・セリフを照合して評価してください。
