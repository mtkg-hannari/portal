---
title: Cloudflare WorkersでサイトとAPIを公開する（静的アセット + D1）
description: Workersの静的アセット配信とD1データベースを組み合わせて、小さなサイトとAPIを公開する構成を解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

PaaSシリーズのCloudflare編です。全体の比較は「PaaSでアプリを公開する」を参照してください。

> 制限や設定は変わります。2026年11月時点の内容を、公式情報で確認してください。

## 全体像

```text
利用者 → Cloudflare のネットワーク
           ├ 静的ファイルがある → そのまま返す
           └ ない（/api/* など） → Worker → D1（SQLite互換のDB）
```

静的サイトの公開には **Pages** もありますが、新しく作る場合は **Workersの静的アセット** を確認してください。既存のPagesもそのまま使えます。

## 構成

```text
myapp/
  public/index.html
  src/index.js
  migrations/0001_init.sql
  wrangler.jsonc
```

`wrangler.jsonc`：

```jsonc
{
  "name": "myapp",
  "main": "src/index.js",
  "compatibility_date": "2026-11-01",
  "assets": { "directory": "./public" },
  "d1_databases": [
    { "binding": "DB", "database_name": "myapp", "database_id": "<作成時に表示されるID>" }
  ]
}
```

`src/index.js`：

```javascript
export default {
  async fetch(request, env) {
    const url = new URL(request.url);

    if (url.pathname === "/api/items" && request.method === "GET") {
      const { results } = await env.DB
        .prepare("SELECT id, name FROM items ORDER BY id LIMIT ?")
        .bind(20)
        .all();
      return Response.json(results);
    }

    return new Response("Not Found", { status: 404 });
  },
};
```

`migrations/0001_init.sql`：

```sql
CREATE TABLE items (
  id   INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL
);
```

## 作成と公開

```bash
npx wrangler login
npx wrangler d1 create myapp                      # 表示されたIDを設定に書く
npx wrangler d1 migrations apply myapp --local    # 手元で確認
npx wrangler dev
npx wrangler d1 migrations apply myapp --remote   # 本番のDBに適用
npx wrangler deploy
```

秘密値は設定ファイルに書かず、登録コマンドを使います。

```bash
npx wrangler secret put API_KEY
```

## 環境を分ける

検証用の環境には、**別のD1データベース** を割り当てます。Wranglerの `env` 設定では、バインディングは環境ごとに指定してください。

## 制限と注意

| 項目 | 内容（無料プランの例） |
| --- | --- |
| 静的ファイルへのリクエスト | 無料・無制限 |
| Workerの実行 | 1日あたりの回数と、CPU時間に上限 |
| D1の容量 | 1データベース500MB、アカウント合計5GB |
| D1の読み書き | 1日あたり読み取り500万行、書き込み10万行。超えるとエラー |

- 読み取りの数は「返した行」ではなく「調べた行」で増えます。**索引** を設定します
- Node.jsのすべての機能が使えるわけではありません。使うライブラリの対応を確認します
- 書き込みが多い、大きなデータベースが必要な場合は、別のデータベースを検討します

## 切り戻し

`npx wrangler rollback` で、以前の版のWorkerに戻せます。**データベースの内容は戻りません。**

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。為替（1ドル=150円で換算）で変わります。公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| 初期費用 | 0円（ドメイン代のみ） |
| Workers Free | $0（1日あたりの上限あり） |
| Workers Paid | アカウントあたり月$5から。毎月1,000万リクエストと3,000万CPUミリ秒を含み、超えた分は100万リクエストあたり$0.30、100万CPUミリ秒あたり$0.02 |
| 静的ファイル | 無料・無制限 |
| 転送量 | 追加料金なし |
| D1 | 有料プランでは無料プランより大きな枠が含まれる（公式で確認） |
| 構築の手間 | 小 |

月300万リクエスト程度なら、有料プランでも月$5（約750円）のままです。転送量に料金がかからないため、画像や動画が多いサイトでも費用が読みやすいのが特徴です。

### モバイルアプリ・IoTで使う場合

- 世界中から速く応答するモバイルアプリのAPIに向いています
- 機器からHTTPSでデータを受けることはできます。常時接続はDurable Objectsで扱えます（別の料金）
- MQTTを直接受けるサービスではありません

## 向き・不向き

| 向いている | 向いていない |
| --- | --- |
| 静的サイト + 小さなAPI | 重い計算や長時間の処理 |
| 世界中で速く表示したい | 既存のサーバー型アプリをそのまま載せたい |
