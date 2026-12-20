# Kashiwazaki SEO Next-Gen Images

![WordPress](https://img.shields.io/badge/WordPress-5.9%2B-blue.svg)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-purple.svg)
![License](https://img.shields.io/badge/License-GPL--2.0--or--later-green.svg)
![Version](https://img.shields.io/badge/version-1.0.5-blue.svg)

WordPress のメディアライブラリの画像（JPEG・PNG・GIF・WebP）を、軽い次世代の画像形式 **WebP・AVIF** に変換し、対応しているブラウザにだけ軽い画像を表示するプラグインです。**元の画像は削除も変更もしません。**

[使い方・マニュアル](https://tsuyoshikashiwazaki.github.io/wp-plugin-kashiwazaki-seo-next-gen-images/) ｜ **[ctkimg 図解マニュアル](https://tsuyoshikashiwazaki.github.io/wp-plugin-kashiwazaki-seo-next-gen-images/ctkimg.html)** ｜ [ctkimg のダウンロード](#ctkimg)

**「WebP は作れるのに AVIF が作れない」ときは？** WordPress の「診断」で使いたい形式を確認してください。GD・Imagick が対応していない形式は、同じサーバーで動く画像変換ツール [ctkimg](https://github.com/TsuyoshiKashiwazaki/cli-ctkimg) で補えます。画像を変換サービスに送る必要はありません。すでに必要な形式を作れる場合は追加不要です。

## 動画で見る

### JPEG・WebP・AVIF の画質と容量を比べる

同じオムライスの写真を 1024 × 683 ピクセルで比べると、JPEG は 95.2 KB、WebP は 30.0 KB、AVIF は 16.2 KB でした。卵のふちを拡大して画質を見比べ、ブラウザが実際に読み込んだ形式と、写真 5 枚分の転送量を Chrome で確かめます。

<a href="https://youtu.be/kzzcHVQOWcY"><img src="docs/images/youtube-comparison.jpg" alt="Kashiwazaki SEO Next-Gen Images で JPEG・WebP・AVIF を比較する実演を YouTube で見る（5分51秒）" width="640"></a>

▶ [YouTubeで動画を見る（5分51秒）](https://youtu.be/kzzcHVQOWcY)

## 主な機能

- **自動変換**: 新しくアップロードした画像を、その場で WebP・AVIF に変換します（時間を区切って変換し、終わらなかった分はあとで続けます）。
- **一括変換**: 既存の画像を管理画面からまとめて変換できます。進み具合を表示し、止めても続きから再開できます。WP-CLI にも対応しています。
- **軽い画像を表示**: ブラウザが使える形式を AVIF → WebP → 元の画像の順に選んで表示します。サーバーの設定ファイルの書き換えは不要で、ページキャッシュとも併用できます。
- **配信テスト**: サーバーが WebP・AVIF を正しく送れるかを確かめ、問題がある形式は自動で表示を止めます。サーバーが種類を正しく送っていないときは、診断タブの「自動で直す」で直せます（画像フォルダの `.htaccess` に種類の指定を書き足します。先にテスト用のフォルダで試し、効かないサーバーでは何も変更しません）。
- **安全な共存**: 元の画像は上書きも削除もしません。他の画像最適化プラグインが作ったファイルも上書き・削除しません。
- **画像の中の情報を引き継ぐ**: 元の画像に入っている情報（撮影者・著作権・撮影日時・カメラの機種・撮影場所・説明文など。EXIF・XMP・IPTC）を、変換した WebP・AVIF にも入れます。
- **診断画面**: サーバーの対応状況（GD・Imagick・ctkimg）、変換の実績（減った容量）を確認できます。
- **外部変換（任意）**: PHP の GD・Imagick が WebP や AVIF を書き出せない環境でも、ctkimg で変換できます。

## 動作要件

- WordPress 5.9 以上
- PHP 7.4 以上
- 使いたい形式を書き出せる GD または Imagick。AVIF を GD で作るには、PHP 8.1 以上と AVIF 対応の GD が必要です。別の方法として、画像を読み込める GD と [ctkimg](#ctkimg) を組み合わせられます。

## インストール

1. このリポジトリのフォルダを `/wp-content/plugins/` にアップロードします。
2. 管理画面の「プラグイン」で「Kashiwazaki SEO Next-Gen Images」を有効化します。
3. 左メニューの「Kashiwazaki SEO Next-Gen Images」を開き、「診断」タブで対応状況を確認します。
4. 既存の画像は「一括変換」タブの「一括変換を開始」で変換します。

## 使い方

- 設定は初期値のままで使えます（WebP の画質 82、AVIF の画質 60、アップロード時に自動変換、記事本文などの画像を切り替え）。
- 変換したファイルは、元のファイル名の後ろに `.webp` / `.avif` を付けた名前で、元の画像と同じフォルダに保存されます（例: `photo.jpg` の隣に `photo.jpg.webp`）。
- 元の表示に戻したいときは、「設定」タブの「変換した画像を表示する」をオフにします。

## ctkimg

### ダウンロード

**手元のパソコンではなく、WordPress が動くサーバーで選びます。** 例えば Windows から Linux x86_64 のレンタルサーバーを管理している場合は Linux 用です。プラグイン一覧の「ctkimg の入手と設定」を押すと、判定できた場合は該当する ZIP に「このサーバーの候補」と表示されます。

| サーバー | ダウンロード | 解凍後に置くファイル |
| --- | --- | --- |
| Linux x86_64 | [Linux 用 ZIP](https://github.com/TsuyoshiKashiwazaki/cli-ctkimg/releases/latest/download/ctkimg-linux-x86_64.zip) | `ctkimg` |
| Windows x64 | [Windows 用 ZIP](https://github.com/TsuyoshiKashiwazaki/cli-ctkimg/releases/latest/download/ctkimg-windows-x86_64.zip) | `ctkimg.exe` |
| macOS 13 以降・Apple Silicon | [macOS 用 ZIP](https://github.com/TsuyoshiKashiwazaki/cli-ctkimg/releases/latest/download/ctkimg-macos-arm64.zip)（実機未確認、Developer ID 署名・公証なし） | `ctkimg` |

[配布ページ（最新版）](https://github.com/TsuyoshiKashiwazaki/cli-ctkimg/releases/latest) · [ZIP の照合用 SHA-256](https://github.com/TsuyoshiKashiwazaki/cli-ctkimg/releases/latest/download/SHA256SUMS.txt) · [画面写真付きの手順・エラーの対処](https://tsuyoshikashiwazaki.github.io/wp-plugin-kashiwazaki-seo-next-gen-images/ctkimg.html)

ctkimg は別配布です。「Code → Download ZIP」「Source code」や再リンク用の ZIP は不要です。対応する OS・CPU が一覧にない場合は、別の環境向けの ZIP を使わないでください。

### レンタルサーバーで使う

ファイルの転送と権限の変更ができれば、ビルドや SSH 操作は不要です。ただし **PHP からの外部プログラム実行** は別の条件です。画像の読み込みと PNG 出力に対応した GD、`proc_open`・`proc_get_status`・`proc_terminate`・`proc_close`、作業用フォルダへの書き込みとハードリンクが必要です。

1. パソコンで ZIP を解凍します。WordPress の「プラグインを追加」にはアップロードしません。
2. ファイルマネージャーまたは SFTP で `public_html` などの公開フォルダの外に専用の `bin` フォルダを作り、表の実行ファイルだけを置きます。Linux で PHP が所有者として動く場合はフォルダとファイルの権限を `700` にします。他の利用者に書き込みを許可しないでください。
3. 「設定」→「ctkimg の入手と設定」を開き、「ctkimg の場所」にファイル名までの絶対パスを入力します。例：`/home/アカウント名/bin/ctkimg`。サイトの URL ではありません。使いたい形式をオンにして「変更を保存」を押します。
4. 「診断」の **ctkimg（外部プログラム）** 行で、使いたい形式の列が「○ 利用可」か確認します。「× 利用不可」なら備考の理由を確認し、修正後に「動作確認をやり直す」を押します。
5. まずメディアライブラリで JPEG を 1 枚試します。設定の保存だけでは既存画像は変わりません。未変換の画像は「一括変換を開始」、変換済みの画像も作り直す場合だけ「すべて作り直す」を使います。

「自動」は形式ごとに Imagick → GD → ctkimg の順で試します。ctkimg を先に試すには「変換エンジン」で「ctkimg（外部プログラム）」を選びます。指定したものが使えない場合は他の候補を試します。

プラグインが作るのは WebP と AVIF です。「PNG・GIF は劣化なしで変換」がオンのときは PNG・GIF の AVIF を作りません。劣化なしの WebP には対応する GD または Imagick が必要です。

### 利用をやめる・以前の設定から移る

「ctkimg の場所」を空欄にして保存すると、変換済みの画像は残したまま外部プログラムの実行を止められます。サーバー側で場所が固定されている場合は管理者に変更を依頼してください。

以前の cavif の場所は引き継ぎません。cavif を優先していた場合は「自動」に戻ります。ctkimg の実行ファイルを指定し直してください。設定画面を使わずに指定する場合は、`wp-config.php` で次の定数を使います（こちらが優先されます）。

```php
define( 'KASHIWAZAKI_NEXT_GEN_IMAGES_CTKIMG', '/home/アカウント名/bin/ctkimg' );
```

### WP-CLI

```bash
wp kashiwazaki-next-gen-images status
wp kashiwazaki-next-gen-images convert [<id>...] [--force] [--retry-failed]
```

## ライセンス

GPL-2.0-or-later。詳しくは [LICENSE](LICENSE) を参照してください。

## 作者

柏崎剛 (Tsuyoshi Kashiwazaki) — https://www.tsuyoshikashiwazaki.jp/profile/
