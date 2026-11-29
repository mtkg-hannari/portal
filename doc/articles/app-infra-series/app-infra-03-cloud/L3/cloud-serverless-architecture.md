---
title: サーバーレス構成の組み立て方（静的配信 + API + 関数 + NoSQL）
description: 画面をCDNで配信し、APIを関数で処理するサーバーレス構成を、AWSの例を中心に、非同期処理と失敗への備えまで解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

| レベル | 内容 |
| --- | --- |
| L1 | 基本用語と、仮想サーバー1台の構成 |
| L2 | コンテナとマネージドデータベース |
| **L3（この記事）** | サーバーレス構成 |
| L4 | IaC、環境分離、CI/CD、監視 |

> 設定例は要点を示すもので、実環境での動作確認はしていません。

## サーバーレスとは

サーバーの台数やOSを管理せず、**リクエストやイベントに応じて処理が動く** 構成です。サーバーがなくなるわけではなく、管理を事業者に任せます。

```text
利用者 → CloudFront（CDN / HTTPS）
           ├ /*      → S3（HTML・JS・画像）
           └ /api/*  → API Gateway → Lambda → DynamoDB
                                        │
                                        └→ SQS → Lambda（メール送信など）
```

| 役割 | AWS | Google Cloud | Azure |
| --- | --- | --- | --- |
| 静的配信 | S3 + CloudFront | Cloud Storage + Cloud CDN | Static Web Apps など |
| 関数 | Lambda | Cloud Run functions | Functions |
| NoSQL | DynamoDB | Firestore | Cosmos DB |
| キュー | SQS | Pub/Sub / Cloud Tasks | Service Bus |
| 認証 | Cognito | Identity Platform | Entra External ID |

## 静的ファイルの配信

- S3は **非公開** のままにし、CloudFrontのOAC（オリジンアクセスコントロール）からだけ読めるようにする
- 独自ドメインの証明書はACMで発行する（CloudFront用は米国東部（バージニア北部）リージョン）
- ファイル名にハッシュが付くものは長くキャッシュし、HTMLは短くする

## API

```javascript
import { DynamoDBClient } from "@aws-sdk/client-dynamodb";
import { DynamoDBDocumentClient, GetCommand } from "@aws-sdk/lib-dynamodb";

// ハンドラーの外で作ると、次の呼び出しで再利用される
const db = DynamoDBDocumentClient.from(new DynamoDBClient({}));

export const handler = async (event) => {
  const id = event.pathParameters?.id;
  if (!id) return { statusCode: 400, body: "id is required" };

  const { Item } = await db.send(
    new GetCommand({ TableName: process.env.TABLE_NAME, Key: { id } }),
  );
  return Item
    ? { statusCode: 200, headers: { "content-type": "application/json" }, body: JSON.stringify(Item) }
    : { statusCode: 404, body: "not found" };
};
```

- 関数の権限は、**必要なテーブルと操作だけ** にする
- 利用者ごとのデータは、「その人のものか」を関数側で必ず確認する
- API側で認証と流量の制限を設定する

## データベースの選び方

DynamoDBは、**どのように検索するか** を先に決めて、キーを設計します。複雑な結合や自由な集計が中心なら、リレーショナルDBのほうが向いています。

関数からリレーショナルDBに接続する場合は、接続数が急増しやすいため、RDS Proxyなどの接続の仲介を検討します。

## 非同期処理と失敗への備え

時間のかかる処理は、APIの応答と分けます。

- キューに入れて、別の関数で処理する
- 何度も失敗したメッセージは **デッドレターキュー** に移し、通知する
- 同じメッセージが2回届いても問題ないように作る（**冪等性**）
- 関数のタイムアウトに合わせて、キューの可視性タイムアウトを長めに設定する

## 気をつけること

| 項目 | 内容 |
| --- | --- |
| コールドスタート | しばらく使われないと、最初の応答が遅くなる |
| 実行時間の上限 | 長い処理は分割する |
| 同時実行数 | 上限を決め、後ろのシステムを守る |
| 無限ループ | 関数の出力が同じ関数を呼ばないようにする |
| 費用 | 呼び出しが少なければ安いが、攻撃やループで急増し得る |

予算の通知に加えて、流量と同時実行数の上限を設定しておきます。

## 費用の目安

> 金額は2026年11月時点の公開情報をもとにした概算です。リージョンで単価が違います。AWSの料金計算ツールで確認してください。

| 項目 | 目安 |
| --- | --- |
| Lambda | 毎月100万リクエストと40万GB秒までは無料。超えた分は従量 |
| API Gateway（HTTP API） | 100万リクエストあたり約$1〜1.3 |
| DynamoDB（オンデマンド） | 読み書きの回数と保存量に比例 |
| CloudFront | 毎月1TBの転送と1,000万リクエストまでは無料 |
| S3 | 1GBあたり月約$0.025 |
| SQS | 毎月100万リクエストまでは無料 |

月10万リクエスト程度の小さなアプリなら、**月$0〜数ドル** に収まることが多いです。使わない時間は費用がかからない一方、攻撃や処理のループで急に増えることがあります。予算の通知と、同時実行数の上限を必ず設定します。

初期の手間は中です。関数の分け方、権限、データの設計に時間がかかります。

### モバイルアプリ・IoTで使う場合

- 利用に波があるモバイルアプリのAPIに向いています。プッシュ通知はAmazon SNSやFCMと組み合わせます
- IoTでは、AWS IoT Coreで機器と接続し、ルールでLambdaやDynamoDBに渡す構成が基本です。費用は接続時間とメッセージ数で決まります

## 向き・不向き

| 向いている | 向いていない |
| --- | --- |
| 利用に波がある、まれに使う | 常に高い負荷がある |
| イベントを起点にした処理 | 長時間の処理や常時接続が中心 |
| 運用の人手を減らしたい | 手元で本番と同じ環境を再現したい |

次のL4では、これらの構成をコードで管理します。
