---
title: RenderでWebサービスとPostgreSQLを公開する（render.yamlで構成を管理）
description: 常駐型のWebアプリとデータベースをRenderで公開し、構成をファイルで管理する方法と、無料プランの注意点を解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

PaaSシリーズのRender編です。全体の比較は「PaaSでアプリを公開する」を参照してください。

> 設定例は要点を示すもので、実際の動作確認はしていません。料金や制限は公式情報で確認してください。

## 全体像

```text
Git に push → Render がビルド → Web Service（常駐） → Render Postgres
                                     ▲
                                   HTTPS（証明書は自動）
```

サーバー型のアプリ（Node.js、Python、Ruby、Go、Dockerイメージなど）を、形を大きく変えずに載せられます。

## 構成をファイルで管理する（Blueprint）

リポジトリの `render.yaml`：

```yaml
services:
  - type: web
    name: myapp
    runtime: node
    plan: starter                  # 有料プランの例
    region: singapore
    buildCommand: npm ci && npm run build
    preDeployCommand: npm run migrate
    startCommand: npm start
    healthCheckPath: /healthz
    envVars:
      - key: DATABASE_URL
        fromDatabase:
          name: myapp-db
          property: connectionString
      - key: SESSION_SECRET
        generateValue: true

databases:
  - name: myapp-db
    plan: basic-256mb              # 現在のプラン名を確認する
    region: singapore
```

ポイントは次のとおりです。

- アプリとデータベースは **同じリージョン** にする。日本向けでは、選べる中で近い地域を確認する
- `preDeployCommand` は **有料のインスタンスで使える機能** です。マイグレーションをここで実行すると、失敗した版は公開されません
- 秘密値はファイルに書かず、`generateValue` や管理画面で設定する

## アプリ側の準備

```javascript
const port = process.env.PORT ?? 10000;
server.listen(port, "0.0.0.0");

process.on("SIGTERM", () => server.close(() => process.exit(0)));
```

- 指定されたポートで、すべてのインターフェースを待ち受ける
- ログは標準出力に書く
- ファイルは再デプロイで消える。必要なら永続ディスクかオブジェクトストレージを使う

## 公開と切り戻し

1. `render.yaml` をコミットしてpushする
2. 管理画面でBlueprintとして取り込む
3. 作成されるリソースと料金を確認する
4. 独自ドメインを追加し、DNSを設定する

以前のデプロイに戻すことはできますが、**データベースは戻りません**。マイグレーションは旧版と互換にします。

## 無料プランの注意

| 項目 | 内容 |
| --- | --- |
| Webサービス | 15分ほどアクセスがないと停止し、次の応答に時間がかかる |
| 実行時間の枠 | 月ごとの上限を超えると停止する |
| PostgreSQL | 作成から30日で期限切れになる |
| ファイル | 保持されない |
| デプロイ前コマンド | 使えない |

無料プランは試用向けです。本番には使わないでください。

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。為替（1ドル=150円で換算）で変わります。公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| 初期費用 | 0円（ドメイン代のみ） |
| ワークスペース | Hobby $0。チームの機能が必要ならPro 月$25（2026年に人数課金から定額に変更） |
| Webサービス Starter | 月$7（0.5 CPU、512MB） |
| Postgres Basic-256mb | 月$6 ＋ ストレージ |
| 構築の手間 | 小 |

小さな本番構成（Starter、Postgres、ストレージ5GB）で **月$14.5前後（約2,200円）** です。性能を上げる、ワーカーを追加する、などで増えます。

### モバイルアプリ・IoTで使う場合

- 常駐するサービスなので、WebSocketによる常時接続を扱えます
- 外部に公開できるのはHTTP(S)です。MQTTを使う場合は、MQTT over WebSocket にします

## 向き・不向き

| 向いている | 向いていない |
| --- | --- |
| 常駐型のWebアプリとAPI | 東京リージョンが必須の要件（対応状況を確認する） |
| 構成をファイルで管理したい | ネットワークを細かく設計したい（クラウドを検討） |
