---
title: Firebaseでモバイルアプリのバックエンドを作る（Firestore・セキュリティルール・プッシュ通知・費用）
description: Firebaseの認証、Firestore、セキュリティルール、Cloud Functions、プッシュ通知を使ったモバイルアプリの構成と、従量課金で費用が増える仕組みを解説します。
pubDate: 2026-11-29
category: Technology
draft: true
---

BaaSシリーズのFirebase編です。全体の考え方は[BaaSの記事](/journal/baas-overview/)を参照してください。

> 設定例は要点を示すもので、実際の動作確認はしていません。料金と制限は2026年11月時点の情報です。

## 全体像

```text
Flutterアプリ ──→ Firebase
                   ├ Authentication（ログイン）
                   ├ Firestore ＋ Security Rules
                   ├ Cloud Storage（画像）
                   ├ Cloud Functions（秘密の処理、通知の送信）
                   ├ Cloud Messaging（プッシュ通知）
                   └ App Check（正規のアプリかを確認）
```

## 手順1：プロジェクトを作る

1. プロジェクトを作り、iOSとAndroidのアプリを登録する
2. Firestoreの場所に **asia-northeast1（東京）** を選ぶ。**作成後は変更できません**
3. ログインの方法を有効にする
4. 本番と検証で、プロジェクトを分ける

```bash
dart pub global activate flutterfire_cli
flutterfire configure --project=<プロジェクトID>
```

## 手順2：データの形を決める

Firestoreは、**画面で必要な形** にデータを置きます。結合ができないため、SQLのように正規化しすぎないことが大切です。

```text
users/{uid}
  notes/{noteId}  { body: "...", createdAt: <時刻> }
```

## 手順3：セキュリティルールを書く

```text
rules_version = '2';
service cloud.firestore {
  match /databases/{database}/documents {
    match /users/{uid}/notes/{noteId} {
      allow read, delete: if request.auth != null && request.auth.uid == uid;
      allow create, update: if request.auth != null
        && request.auth.uid == uid
        && request.resource.data.keys().hasOnly(['body', 'createdAt'])
        && request.resource.data.body is string
        && request.resource.data.body.size() <= 2000;
    }
  }
}
```

- 書かれていない場所は、すべて拒否されます
- 作成時の「テストモード」のルールは、期限が来るまで **誰でも読み書きできます**。必ず置き換えます
- ルールはエミュレーターでテストし、ファイルで管理します

```bash
firebase emulators:start
firebase deploy --only firestore:rules
```

## 手順4：アプリから使う（Flutter）

```dart
final uid = FirebaseAuth.instance.currentUser!.uid;
final notes = FirebaseFirestore.instance.collection('users').doc(uid).collection('notes');

Future<void> addNote(String body) =>
    notes.add({'body': body, 'createdAt': FieldValue.serverTimestamp()});

Stream<QuerySnapshot<Map<String, dynamic>>> watchNotes() =>
    notes.orderBy('createdAt', descending: true).limit(50).snapshots();
```

Firestoreはオフラインのキャッシュを持ち、電波が戻ると自動で同期します。

## 手順5：プッシュ通知と関数

通知の送信やほかの利用者への処理は、Cloud Functionsで行います。Cloud Functionsは **有料のBlazeプランが必要** です。

```javascript
const { onDocumentCreated } = require("firebase-functions/v2/firestore");
const { getMessaging } = require("firebase-admin/messaging");
const { initializeApp } = require("firebase-admin/app");

initializeApp();

exports.notifyOnNote = onDocumentCreated(
  { document: "users/{uid}/notes/{noteId}", region: "asia-northeast1" },
  async (event) => {
    // 送信先の端末トークンは、アプリ側で保存しておく（ここでは topic を使う例）
    await getMessaging().send({
      topic: `user-${event.params.uid}`,
      notification: { title: "メモを保存しました" },
    });
  },
);
```

## 費用が増える仕組み

Firestoreは **読み取り、書き込み、削除の回数** で課金されます。

- 一覧画面を開くたびに、表示した件数分の読み取りが発生する
- リアルタイムの監視は、変更があるたびに読み取りが発生する
- 件数の上限のない検索は、思わぬ回数になる

対策：

- 必ず `limit` を付け、ページ分けをする
- 集計値は、書き込み時に別のドキュメントへ保存しておく
- 予算の通知を設定する。**通知は課金を止めません**

## 費用の目安

> 為替（1ドル=150円で換算）で変わります。公式の料金ページで確認してください。

| 項目 | 目安 |
| --- | --- |
| 初期費用 | 0円（アプリの配布にはApple年$99、Google Play 1回$25） |
| Spark（無料） | $0。Firestoreは1日5万回の読み取り、2万回の書き込み、保存1GiB。Cloud Functionsは使えない |
| Blaze（従量） | 無料枠を超えた分だけ支払う。Firestoreは10万回あたり数セント〜十数セント（場所と操作で違う） |
| 認証 | メールやSNSのログインは月5万人まで無料。電話番号の認証はSMSごとに課金 |
| プッシュ通知（FCM） | 無料 |
| 構築の手間 | 小〜中（データの形とルールの設計） |

利用者が数百人の小さなアプリなら、Blazeでも月$0〜数ドルに収まることが多いです。利用者や画面の更新回数が増えると、読み取りの回数に比例して増えます。

## まとめ

- Firestoreの場所は最初に東京を選ぶ（後から変えられない）
- テストモードのルールは必ず置き換える
- 費用は読み書きの回数で決まる。`limit` と予算の通知を忘れない
- プッシュ通知とオフラインの同期は、Firebaseの強み
