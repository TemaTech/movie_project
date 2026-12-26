# CLAUDE.md

映画の興行収入ランキングサイト [mubiran.com](https://mubiran.com)。コードを読んでも分からない前提と、確かめ方だけを書く。

## 仕組み

- 公開しているのは静的サイト。`app/Console/Commands/ExportStaticSite.php`（`site:export-static`）が HTML を書き出し、Cloudflare Pages に置く。
  `routes/web.php` と `resources/views/` の Laravel の画面は公開していない。見た目を直すときは書き出し側と `resources/js`・`resources/css` を変える。
- 一覧などは、PHP が書き出した HTML を読み込み後に JS が描き直す。表示を変えるときは両方を直す。
- 既定のブランチは `features/movie_master`。merge すると、1日4回の定期実行（`.github/workflows/publish-static-site.yml`）で本番に出る。
  この実行はテストを流さないので、PR を出す前の確認が最後になる。
- 興行収入の履歴は `box-office-history` ブランチに貯まる。作業ブランチの `data/history` は変えない（[docs/box-office-history.md](docs/box-office-history.md)）。

## 確認コマンド

- テスト: `php vendor/bin/phpunit`（6秒ほど。`.env` も MySQL も要らない。`vendor` が無ければ先に `composer install`）。
  `app/` などを変えていれば、作業を終えるときに自動でも流れる（`.claude/hooks/stop-check.sh`）。
- サイトの書き出し: `bash scripts/preview-site.sh`（MySQL も Docker も要らない。30秒ほど。そのパソコンで初めてのときだけ20分ほど）。
  見るときは `php -S 127.0.0.1:8123 -t dist`（`.claude/launch.json` の `site` と同じ）。

## PR の出し方

- PR の分け方・順番・題名・本文は Claude に任されている。聞かずに決めて、作るところまで進める。
- PR は `features/movie_master` に向け、ほかの PR に積み重ねない。
- コードを変えたら、PR を出す前に `verify` スキル（`.claude/skills/verify/`）を済ませる。`/code-review medium` と、本当の不具合の修正まで含む。
- merge は利用者が頼んだときだけ行う。

このリポジトリは公開されている。キー・個人情報・未公開の計画を、コード・PR・コミットに書かない。
