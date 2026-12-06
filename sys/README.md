# はんなりdev ポータル（Astro / 静的サイト）

はんなりdev のランディングページです。**Astro** で書き、ビルドすると**完全な静的ファイル**（HTML・CSS・JS・画像）になります。サーバー側のプログラムはお問い合わせフォームの受付（`public/api/contact.php`）だけで、データベースは使いません。さくらのレンタルサーバーにそのままアップロードできます。

- デザイン: カラー「浅葱と砂」× フォント「丸ゴシック（M PLUS Rounded 1c）」で確定
- 構成: トップページ／Journal（記事一覧・記事ページ）／プライバシーポリシー／404 ページ
- 計測: Google タグマネージャー（`GTM-KXK4SKRQ`）を `src/layouts/Layout.astro` に設置済み
- 旧版（Vite + React 版）は `../archive/sys-vite-20261122/`、公開用ビルドは `../release/v1-vite-dist/` に保管しています

## 必要なもの

Node.js 22.12 以上と npm。

## コマンド

```bash
npm install        # 初回だけ。依存パッケージを入れる
npm run dev        # 開発サーバー（http://localhost:4321/）
npm run build      # 本番ビルド → dist/ に出力
npm run preview    # ビルド結果をローカルで確認（http://localhost:4321/）
npm run check      # 型チェック（Astro / TypeScript）
npm run og         # OGP画像（public/og.jpg）をトップのイラストから作り直す
```

## さくらのレンタルサーバーへの公開手順

1. `npm run build` を実行します。
2. 生成された **`dist/` フォルダの中身**（`index.html`・`_astro/`・`journal/`・`privacy/`・`404.html`・`robots.txt`・`sitemap-*.xml`・`.htaccess` など）を、公開フォルダ（通常は `www`。独自ドメインならそのドメイン用のフォルダ）へアップロードします。
   - `dist` フォルダ自体ではなく、**中身**を置いてください。
   - **`.htaccess`（ドットで始まるファイル）も忘れずに**アップロードしてください。ファイルマネージャや FTP ソフトの設定で「隠しファイルを表示」にしないと見えないことがあります。
3. 更新のたびに `_astro/` 内のファイル名が変わります。**古い `_astro/` フォルダを削除してから**上げ直すと、不要なファイルが残りません（アップロード中の数十秒は表示が崩れる可能性があるため、アクセスの少ない時間帯が安全です）。
4. 公開後、トップ・`/privacy/`・存在しない URL（404 ページ）・`/sitemap-index.xml` を確認します。

### 公開URLとフォルダの設定

- 公開 URL は `astro.config.mjs` の `SITE`（既定: `https://hannari.dev`）です。**実際のドメインと違う場合は書き換えて**から再ビルドしてください（canonical・OGP・sitemap・robots.txt に使われます）。環境変数 `SITE_URL` でも指定できます。
- **ドメイン直下**に置く前提です。サブフォルダ（例: `www/portal/`）に置く場合は、`astro.config.mjs` の `defineConfig` に `base: "/portal/"` を追加し、`public/.htaccess` の `ErrorDocument` のパスも合わせてください。
- HTTPS への自動転送は `public/.htaccess` の末尾にコメントアウトして用意してあります。SSL の設定後に、動作を確認しながら有効化してください。

## お問い合わせフォームの送信先設定（重要）

フォームの内容は `public/api/contact.php` が受け取り、メールで送ります（さくらのレンタルサーバーの PHP 8）。保存はしません。

受信するメールアドレスは、サーバーの設定ファイル `~/hannari-contact-config.php` に書きます。**初回の公開前に一度だけ**作成してください。見本は `contact-config.example.php` です。

```php
<?php
return [
    'to' => 'you@example.com',
];
```

- 置き場所は**ホームディレクトリ直下**です。`~/www/` の中は公開されるため、置かないでください。`contact.php` は自分の 3 つ上のフォルダ（`~/www/<ドメイン>/api/` から見てホーム）を読みます。公開フォルダの階層が違う場合は `contact.php` を調整します。
- アップロードの対象外なので、ビルドや再アップロードをしても設定は消えません。
- ファイルがないと送信されず、フォームには「送信できませんでした」と表示されます。
- このリポジトリは公開されています。実際のアドレスを入れたファイルはコミットしないでください。

| 設定 | 場所 | 意味 |
| --- | --- | --- |
| `to` | `~/hannari-contact-config.php`（サーバー） | 受信するメールアドレス。 |
| `FROM_ADDRESS` | `public/api/contact.php` | 送信元（既定: `noreply@hannari.dev`）。 |
| `ALLOWED_ORIGINS` | 同上 | 送信を受け付けるサイトの URL。ドメインを変えたら書き換えます。 |
| `FORM_ENDPOINT` | `src/config.ts` | 送信先の URL（既定: `/api/contact.php`）。 |
| `CONTACT_EMAIL` | `src/config.ts` | `FORM_ENDPOINT` を空にした場合の mailto フォールバック。 |

送信される JSON の形式:

```json
{
  "name": "お名前",
  "email": "メールアドレス",
  "company": "会社名・団体名（任意）",
  "topic": "software | consulting | other",
  "message": "お問い合わせ内容",
  "website": "（ボット対策の見えない欄。通常は空）"
}
```

- 成功の応答は `{"ok": true}` です。同じ IP からの送信は 60 秒に 1 回までです。
- `npm run dev` と `npm run preview` では PHP が動かないため、送信は失敗の表示になります。
- 公開後の確認: ① ブラウザーで `/api/contact.php` を開き、`{"ok":false,"error":"method_not_allowed"}` が出ること（PHP のソースが表示される場合は PHP が動いていないので、すぐに削除してください）。② フォームからテスト送信し、メールが届くこと（迷惑メールフォルダも確認）。

## Journal（記事）の書き方

記事は Markdown ファイルです。管理画面はありません。

1. `src/content/journal/_template.md` をコピーし、作成日に合わせて `src/content/journal/YYMM/YYYY-MM-DD-記事の英数字名.md` に保存します。例: `2611/2026-11-22-what-is-requirements-definition.md`。公開URLは `/journal/記事の英数字名/` なので、英数字名は全記事で一意にします。
2. 先頭の設定（タイトル・要約・日付・カテゴリ）を書き換え、本文を書きます。
3. 公開する準備ができたら `draft: false` にします（`true` の間はビルドに含まれません）。
4. `npm run build` → `dist/` をアップロード。トップページの Journal 欄（最新3本）、`/journal/`（一覧）、記事ページ、sitemap が自動で更新されます。

記事が1本もない間は、ビルド時に「No files found」という警告が出ますが、問題ありません（記事を追加すると出なくなります）。`_` で始まるファイルは公開されません。

記事の挿絵は `src/assets/journal/` に置き、記事から `![説明](../../assets/journal/ファイル名.webp)` の形でリンクします。詳しくは `src/assets/journal/README.md` を参照してください。

## 構成

```
.
├── astro.config.mjs        Astro 設定（静的出力・Tailwind・React・sitemap）
├── package.json
├── public/                 そのまま dist/ にコピーされるファイル
│   ├── .htaccess           さくら（Apache）向け: 404・圧縮・キャッシュ・ヘッダー
│   ├── api/contact.php     お問い合わせフォームの受付（メール送信）
│   ├── favicon.svg         仮のアイコン（差し替え可）
│   └── og.jpg              SNS共有用の画像（npm run og で再生成）
├── scripts/make-og.mjs     OGP画像の生成
└── src/
    ├── assets/images/      イラスト mco7-1〜6.webp（ビルド時に最適化される）
    ├── assets/journal/     Journal 記事の挿絵（ビルド時に最適化される）
    ├── config.ts           フォーム送信先の設定
    ├── content.config.ts   Journal 記事の項目定義
    ├── content/journal/    Journal 記事（Markdown）
    ├── layouts/Layout.astro  共通の <head>（GTM・OGP・フォント）・ヘッダー・フッター・スクロール演出
    ├── components/         各セクション（.astro）／お問い合わせフォーム（InquiryForm.tsx のみ React）
    ├── pages/              index / journal / privacy / 404 / robots.txt
    └── styles/global.css   デザイン（色・フォント・タイポグラフィ・演出）
```

- 静的な部分は JavaScript なしの HTML です。JS を読み込むのは、お問い合わせフォーム（画面に入ったとき）とスクロール演出・メニューの小さなスクリプトだけです。
- 色・フォントは `src/styles/global.css` 冒頭の `:root` で定義しています。

## イラストについて

`src/assets/images/` のイラスト6点（mco7-1〜6）は、建築をモチーフとしたデザイン素材です。
