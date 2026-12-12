---
id: 003
title: 保存データに設問の版の番号を加える
assignee: IMPL
files:
  - org/index.html
  - org/save.php
depends_on: [002]
---

# 目的

設問の文言は今後変わる予定がある。文言を変えると、同じ `"a"` `"b"` でも意味が変わる。
変更の前後の回答を集計のときに分けられるように、保存データに設問の版の番号を入れる。

ユーザの依頼（2026-12-12）: 「設問の文言の変更予定はありそうなので、保存データを加えてほしい」

# 範囲

変更してよいのは frontmatter の `files` にある2つだけ。
`org/index.html` は下の「仕様 1」の箇所だけを変える。HTML の要素、CSS、画面の文言、設問、集計の計算は変えない。
`org/save.php` はタスク 002 を終えた状態から変える（日付フォルダへの保存を保つ）。

# 仕様

## 1. `org/index.html`

- `const LENSES` の直前に、設問の版の番号を定数で置く。名前は `QUESTIONS_VERSION`、値は `1`（いまの文言）。
- 定数の上に、番号を上げる条件を日本語のコメントで書く。条件は次のとおり。
  - 場面の文、選択肢の文、切り口の名前や両側の名前を変えたとき
  - 設問を足した、減らした、ID の対応を変えたとき
  - タイプの決め方（寄りの判定、コードの割り当て）を変えたとき
  - タイプの名前や説明文、デザインだけを変えたときは上げない
- `record()` の戻り値に `questionsVersion: QUESTIONS_VERSION` を足す。
- `record()` の `version` を `4` から `5` に上げる（保存形式に項目が増えたため）。
- `version` と `last.record` を参照している箇所はほかに1つだけで、`last.record.resultCode` を読んでいる。この動きは変えない。

## 2. `org/save.php`

- `questionsVersion` を受け取る。値は 1 以上 9999 以下の整数。
- `questionsVersion` がない送信も受け付ける。利用者のブラウザに古い `index.html` が残っている間の回答を捨てないため。その場合は `null` として保存する。
- 値があって整数でない、または範囲外のときは 400。
- それ以外の余分なキーが 400 になる動きは保つ。
- 保存するファイルでは `version` の次に `questionsVersion` を置く。

# 検証（実行して結果をレポートに書く）

`org/json/` を汚さないため、`save.php` を一時フォルダ（`$TMPDIR` の下）に複製して確かめる。sandbox では `-d opcache.lockfile_path=$TMPDIR` が要る。

1. `php -l org/save.php` が通る。
2. 次を確かめる。
   - `version: 5` と `questionsVersion: 1` の送信 → 200。保存されたファイルに `questionsVersion: 1` がある。
   - `questionsVersion` のない送信（`version: 4`）→ 200。保存されたファイルの `questionsVersion` が `null`。
   - `questionsVersion` が `0`、`10000`、`1.5`、`"1"`、`null` → 400。
   - 余分なキー → 400（変わらない）。
   - タスク 002 の確認（日付フォルダへの保存、同じ `id` の上書き）が変わらず通る。
3. ブラウザ（またはヘッドレスの手段）で、一時フォルダに複製した `index.html` と `save.php` を開き、20問に答えて結果画面まで進む。保存されたファイルに `version: 5` と `questionsVersion: 1` があることを確かめる。確かめられない場合は、その旨と理由をレポートに書く。
4. `org/index.html` は git に未登録で `git diff` が使えない。変更した行番号と、変更前後の文字列をレポートにそのまま書く。
5. 立てたサーバを止め、一時フォルダを消す。`org/json/` に `.htaccess` 以外が増えていないことを確かめる。

# 受入条件

- 検証 1〜2 がすべて通る。
- `org/index.html` の変更が、定数とコメントの追加、`record()` の2か所だけである。

# 注意

- コミットと push はしない。
- 仕様で決まっていない点で成果に影響するものは、決めずに「IMPLからの質問」として返す。
